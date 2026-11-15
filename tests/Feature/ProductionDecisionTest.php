<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\ProductionBatchStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Production\Record;
use App\Livewire\Production\Verify;
use App\Models\Activity;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\ProductionService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Part 5.3: the monitor confirms or rejects a batch, and its recorder
 * withdraws it while it waits. Rejecting or withdrawing gives the flour
 * and the materials back to stock.
 */
class ProductionDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $baker;

    private User $monitor;

    private Material $yeast;

    private ProductionService $production;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->baker = User::factory()->create(['name' => 'مسؤول الإنتاج'])->assignRole(DefaultRole::ProductionManager);
        $this->monitor = User::factory()->create(['name' => 'المراقب'])->assignRole(DefaultRole::Monitor);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->yeast = app(MaterialService::class)->create($owner, 'خميرة', 'kg', '0');
        $this->production = app(ProductionService::class);
        $this->stock = app(StockService::class);

        $this->stock->record(Material::flour(), StockDirection::In, '500', StockMovementType::Purchase, $owner);
        $this->stock->record($this->yeast, StockDirection::In, '10', StockMovementType::Purchase, $owner);
    }

    private function bake(?User $by = null): ProductionBatch
    {
        return $this->production->record(
            $by ?? $this->baker,
            Product::query()->where('name', 'خبز بلدي')->sole(),
            '50',
            '47',
            '1.5',
            [['material_id' => $this->yeast->id, 'quantity' => '0.5']],
            (string) Str::uuid(),
        );
    }

    public function test_the_monitor_confirms_a_batch_and_its_stock_stays_used(): void
    {
        $batch = $this->production->verify($this->monitor, $this->bake());

        $this->assertSame(ProductionBatchStatus::Verified, $batch->status);
        $this->assertSame($this->monitor->id, $batch->decided_by);
        $this->assertNotNull($batch->decided_at);
        $this->assertSame('450.000', $this->stock->balance(Material::flour()));
        $this->assertSame(1, Activity::where('description', ActivityDescription::ProductionVerified->value)->count());
    }

    public function test_rejecting_gives_the_flour_and_materials_back_linked_to_the_batch(): void
    {
        $batch = $this->production->reject($this->monitor, $this->bake(), '  الخبز الموزون أقل مما سُجّل  ');

        $this->assertSame(ProductionBatchStatus::Rejected, $batch->status);
        $this->assertSame('الخبز الموزون أقل مما سُجّل', $batch->decision_note);
        $this->assertSame('500.000', $this->stock->balance(Material::flour()));
        $this->assertSame('10.000', $this->stock->balance($this->yeast));

        $returns = StockMovement::query()->where('type', StockMovementType::ProductionReturn)->get();
        $this->assertCount(2, $returns);
        $this->assertTrue($returns->every(fn (StockMovement $movement): bool => $movement->source->is($batch) && $movement->direction === StockDirection::In));

        $this->assertSame(1, Activity::where('description', ActivityDescription::ProductionRejected->value)->count());
    }

    public function test_the_recorder_withdraws_their_own_waiting_batch_and_no_one_elses(): void
    {
        $batch = $this->production->cancel($this->baker, $this->bake(), 'كتبت وزن الطحين خطأ');

        $this->assertSame(ProductionBatchStatus::Cancelled, $batch->status);
        $this->assertSame('500.000', $this->stock->balance(Material::flour()));
        $this->assertSame(1, Activity::where('description', ActivityDescription::ProductionCancelled->value)->count());

        $other = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        try {
            $this->production->cancel($other, $this->bake(), 'ليست دفعتي لكن أريد إلغاءها');
            $this->fail('Someone else withdrew the batch.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('من سجّلها', $exception->validator->errors()->first('reason'));
        }
    }

    public function test_a_reason_is_needed_and_a_decided_batch_is_decided_once(): void
    {
        $batch = $this->bake();

        foreach (['', '   ', 'خطأ', str_repeat('س', 501)] as $reason) {
            try {
                $this->production->reject($this->monitor, $batch, $reason);
                $this->fail("Rejected with the reason [{$reason}].");
            } catch (ValidationException) {
            }
        }

        $this->assertSame(ProductionBatchStatus::Pending, $batch->fresh()->status);
        $this->production->verify($this->monitor, $batch);

        foreach ([
            fn () => $this->production->verify($this->monitor, $batch),
            fn () => $this->production->reject($this->monitor, $batch, 'رفض بعد التأكيد'),
            fn () => $this->production->cancel($this->baker, $batch, 'إلغاء بعد التأكيد'),
        ] as $decide) {
            try {
                $decide();
                $this->fail('A decided batch was decided again.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('مؤكدة', $exception->validator->errors()->first('reason'));
            }
        }

        $this->assertSame('450.000', $this->stock->balance(Material::flour()));
        $this->assertSame(0, StockMovement::query()->where('type', StockMovementType::ProductionReturn)->count());
    }

    public function test_only_the_monitor_decides_and_only_a_recorder_withdraws(): void
    {
        $batch = $this->bake();
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        foreach ([
            fn () => $this->production->verify($this->baker, $batch),   // the one who baked does not confirm it
            fn () => $this->production->reject($cashier, $batch, 'سبب كافٍ للرفض'),
            fn () => $this->production->cancel($this->monitor, $batch, 'سبب كافٍ للإلغاء'),
        ] as $decide) {
            try {
                $decide();
                $this->fail('Decided without the permission.');
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame(ProductionBatchStatus::Pending, $batch->fresh()->status);
    }

    public function test_no_one_confirms_a_batch_they_recorded_the_owner_included(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $batch = $this->bake($owner);

        try {
            $this->production->verify($owner, $batch);
            $this->fail('The owner confirmed their own batch.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('سجّلتها', $exception->validator->errors()->first('reason'));
        }

        $this->assertSame(ProductionBatchStatus::Pending, $batch->fresh()->status);

        // Rejecting it stays open: it only gives the stock back.
        $this->production->reject($owner, $batch, 'وزن الخبز مكتوب خطأ');
        $this->assertSame('500.000', $this->stock->balance(Material::flour()));

        $this->actingAs($owner);
        $other = $this->bake($owner);

        Livewire::test(Verify::class)
            ->assertSee('سجّلتها أنت، فيؤكدها مراقب غيرك.')
            ->assertDontSeeHtml("aria-label=\"تأكيد الدفعة #{$other->id}\"")
            ->assertSeeHtml("aria-label=\"رفض الدفعة #{$other->id}\"")
            ->call('verify', $other->id)
            ->assertDispatched('toast', message: 'لا تؤكد دفعة سجّلتها. يؤكدها مراقب غيرك.', type: 'error');

        $this->assertSame(ProductionBatchStatus::Pending, $other->fresh()->status);
    }

    public function test_the_recorder_still_sees_and_withdraws_a_batch_waiting_from_before_midnight(): void
    {
        $this->travelTo(today()->subDay()->setTime(23, 50));
        $waiting = $this->bake();
        $confirmed = $this->production->verify($this->monitor, $this->bake());
        $this->travelBack();

        $this->actingAs($this->baker);

        Livewire::test(Record::class)
            ->assertSee('دفعاتك اليوم والمنتظرة')
            ->assertSeeHtml("aria-label=\"إلغاء الدفعة #{$waiting->id}\"")
            ->assertSeeHtml("wire:key=\"batch-{$waiting->id}\"")
            ->assertDontSeeHtml("wire:key=\"batch-{$confirmed->id}\"")   // decided yesterday: no longer listed
            ->call('startCancelling', $waiting->id)
            ->set('cancelReason', 'كتبت وزن الطحين خطأ')
            ->call('cancel')
            ->assertHasNoErrors();

        $this->assertSame(ProductionBatchStatus::Cancelled, $waiting->fresh()->status);
    }

    public function test_the_database_keeps_a_decided_batch_as_it_is(): void
    {
        $batch = $this->production->reject($this->monitor, $this->bake(), 'الخبز الموزون أقل');

        foreach ([['status' => 'verified'], ['decision_note' => 'سبب آخر'], ['status' => 'pending']] as $change) {
            try {
                DB::table('production_batches')->where('id', $batch->id)->update($change);
                $this->fail('The database let a decided batch change.');
            } catch (QueryException) {
            }
        }

        $this->assertSame('الخبز الموزون أقل', $batch->fresh()->decision_note);
    }

    public function test_the_monitor_screen_confirms_and_rejects_with_a_reason(): void
    {
        $first = $this->bake();
        $second = $this->bake();
        $this->actingAs($this->monitor);

        Livewire::test(Verify::class)
            ->assertSee("دفعة #{$first->id}")
            ->assertSee('مسؤول الإنتاج')
            ->call('verify', $first->id)
            ->call('startRejecting', $second->id)
            ->assertSet('rejectingId', $second->id)
            ->set('rejectReason', 'قصير')
            ->call('reject')
            ->assertHasErrors('rejectReason')
            ->set('rejectReason', 'الخبز الموزون أقل مما سُجّل')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertSet('rejectingId', null)
            ->assertSee('لا دفعات بانتظار التأكيد')
            ->assertSee('قُرّرت اليوم');

        $this->assertSame(ProductionBatchStatus::Verified, $first->fresh()->status);
        $this->assertSame(ProductionBatchStatus::Rejected, $second->fresh()->status);
        $this->assertSame('450.000', $this->stock->balance(Material::flour()));
    }

    public function test_the_monitor_screen_says_so_when_another_monitor_decided_first(): void
    {
        $batch = $this->bake();
        $this->actingAs($this->monitor);
        $screen = Livewire::test(Verify::class);

        $this->production->verify(User::factory()->create()->assignRole(DefaultRole::Monitor), $batch);

        $screen->call('verify', $batch->id)
            ->assertDispatched('toast', message: "دفعة الإنتاج #{$batch->id} مؤكدة.", type: 'error');
        $this->assertSame(1, Activity::where('description', ActivityDescription::ProductionVerified->value)->count());
    }

    public function test_the_recorder_withdraws_a_waiting_batch_from_the_record_screen(): void
    {
        $mine = $this->bake();
        $theirs = $this->bake(User::factory()->create()->assignRole(DefaultRole::ProductionManager));
        $this->actingAs($this->baker);

        Livewire::test(Record::class)
            ->call('startCancelling', $mine->id)
            ->assertSet('cancellingId', $mine->id)
            ->set('cancelReason', 'كتبت وزن الطحين خطأ')
            ->call('cancel')
            ->assertHasNoErrors()
            ->assertSet('cancellingId', null)
            ->assertSee('ملغاة')
            ->assertSee('كتبت وزن الطحين خطأ');

        $this->assertSame(ProductionBatchStatus::Cancelled, $mine->fresh()->status);

        Livewire::test(Record::class)
            ->call('startCancelling', $theirs->id)
            ->assertNotFound();

        $this->assertSame(ProductionBatchStatus::Pending, $theirs->fresh()->status);
    }

    public function test_the_monitor_screen_is_for_whoever_verifies_production(): void
    {
        $this->actingAs($this->monitor)->get(route('production.verify'))->assertOk()->assertSee('تأكيد الإنتاج');

        foreach ([DefaultRole::Cashier, DefaultRole::ProductionManager] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('production.verify'))
                ->assertForbidden();
        }
    }
}
