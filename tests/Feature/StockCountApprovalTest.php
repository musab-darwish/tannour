<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\StockCountStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Materials\Show as MaterialShow;
use App\Livewire\StockCounts\Show;
use App\Models\Activity;
use App\Models\Material;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\StockCountService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StockCountApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private Material $yeast;

    private Material $salt;

    private StockCountService $counts;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->accountant = User::factory()->create(['name' => 'المحاسب'])->assignRole(DefaultRole::Accountant);
        $materials = app(MaterialService::class);
        $this->yeast = $materials->create($this->accountant, 'خميرة', 'kg', '0');
        $this->salt = $materials->create($this->accountant, 'ملح', 'kg', '0');
        $this->counts = app(StockCountService::class);
        $this->stock = app(StockService::class);

        $this->stock->record($this->yeast, StockDirection::In, '10', StockMovementType::Purchase, $this->accountant);
    }

    /**
     * Counted by the accountant and sent: yeast 8 (10 recorded), salt 25 (none recorded).
     */
    private function submitted(string $yeast = '8', string $salt = '25'): StockCount
    {
        $count = $this->counts->start($this->accountant, [$this->yeast->id, $this->salt->id]);

        foreach ([[$this->yeast, $yeast], [$this->salt, $salt]] as [$material, $actual]) {
            $this->counts->record($this->accountant, $count->items()->where('material_id', $material->id)->sole(), $actual);
        }

        return $this->counts->submit($this->accountant, $count);
    }

    public function test_approving_turns_each_difference_into_an_adjustment(): void
    {
        $count = $this->counts->approve($this->owner, $this->submitted());

        $this->assertSame(StockCountStatus::Approved, $count->status);
        $this->assertSame($this->owner->id, $count->decided_by);

        $this->assertSame('8.000', $this->stock->balance($this->yeast));
        $this->assertSame('25.000', $this->stock->balance($this->salt));   // the opening balance, from the first count

        $out = StockMovement::query()->where('material_id', $this->yeast->id)->where('type', StockMovementType::StockCount)->sole();
        $this->assertSame(StockDirection::Out, $out->direction);
        $this->assertSame('2.000', $out->quantity);
        $this->assertTrue($out->source->is($count));
        $this->assertSame('الجرد #'.$count->id, $out->sourceLabel());

        $this->assertSame(StockDirection::In, StockMovement::query()->where('material_id', $this->salt->id)->sole()->direction);
        $this->assertSame(1, Activity::where('description', ActivityDescription::StockCountApproved->value)->count());
    }

    public function test_a_movement_after_the_count_stays_where_it_is(): void
    {
        $count = $this->submitted();

        // Bought after the yeast was counted (8 of 10).
        $this->stock->record($this->yeast, StockDirection::In, '5', StockMovementType::Purchase, $this->accountant);

        $this->counts->approve($this->owner, $count);

        $this->assertSame('13.000', $this->stock->balance($this->yeast));
    }

    public function test_a_count_that_matches_changes_nothing(): void
    {
        $this->counts->approve($this->owner, $this->submitted('10', '0'));

        $this->assertSame(0, StockMovement::query()->where('type', StockMovementType::StockCount)->count());
    }

    public function test_a_shortage_the_store_no_longer_covers_is_refused_and_the_count_rejected(): void
    {
        $count = $this->submitted('8');
        $this->stock->writeOff($this->yeast, $this->accountant, '9', 'استُخدمت في العجين');   // 1 left; the count takes 2 out

        try {
            $this->counts->approve($this->owner, $count);
            $this->fail('Approved a shortage the store no longer holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('خميرة', $exception->errors()['count'][0]);
        }

        $this->assertSame(StockCountStatus::Submitted, $count->fresh()->status);
        $this->assertSame(0, StockMovement::query()->where('type', StockMovementType::StockCount)->count());

        $count = $this->counts->reject($this->owner, $count, 'استُخدمت الخميرة بعد العدّ، أعيدوا العدّ');
        $this->assertSame(StockCountStatus::Rejected, $count->status);
        $this->assertSame(1, Activity::where('description', ActivityDescription::StockCountRejected->value)->count());

        // Another count may start now.
        $this->assertSame(StockCountStatus::Draft, $this->counts->start($this->accountant)->status);
    }

    public function test_only_a_sent_count_is_decided_and_only_by_whoever_approves(): void
    {
        $draft = $this->counts->start($this->accountant, [$this->yeast->id]);

        foreach ([fn () => $this->counts->approve($this->owner, $draft), fn () => $this->counts->reject($this->owner, $draft, 'ليس جاهزاً بعد')] as $decide) {
            try {
                $decide();
                $this->fail('A draft was decided.');
            } catch (ValidationException) {
            }
        }

        $this->counts->cancel($this->accountant, $draft, 'نعدّ الكل بدلها');
        $count = $this->submitted();

        try {
            $this->counts->approve($this->accountant, $count);
            $this->fail('Whoever counts approved their own count without the right.');
        } catch (AuthorizationException) {
        }

        try {
            $this->counts->reject($this->owner, $count, 'خطأ');
            $this->fail('Rejected without a proper reason.');
        } catch (ValidationException) {
        }

        $this->counts->approve($this->owner, $count);

        $this->expectException(QueryException::class);
        DB::table('stock_counts')->where('id', $count->id)->update(['status' => 'submitted']);
    }

    public function test_the_owner_approves_from_the_count_page(): void
    {
        $count = $this->submitted();

        // Whoever counts sees no decision to make.
        Livewire::actingAs($this->accountant)->test(Show::class, ['count' => $count])->assertDontSeeHtml('id="decide-title"');

        Livewire::actingAs($this->owner)->test(Show::class, ['count' => $count])
            ->assertSee(['الاعتماد', 'خميرة', 'يخرج', 'ملح', 'يدخل', '25'])
            ->call('approve')
            ->assertSee(['معتمد', 'أبو خالد', 'سُوّيت مادتان']);

        Livewire::actingAs($this->owner)->test(MaterialShow::class, ['material' => $this->yeast])
            ->assertSee(['تسوية جرد', 'نقص في الجرد', 'الجرد #'.$count->id])
            ->assertSee(route('stock-counts.show', $count));
    }

    public function test_a_difference_of_more_than_half_the_record_is_flagged_before_it_is_approved(): void
    {
        // Half is still believable, and nothing was recorded for the salt to be half of.
        $believable = $this->submitted(yeast: '5');
        Livewire::actingAs($this->owner)->test(Show::class, ['count' => $believable])
            ->assertDontSeeText('خطأ كتابة');
        $this->counts->reject($this->owner, $believable, 'نعدّ من جديد');

        // 1 where 10 were recorded: a slip of the keys, as likely as a loss.
        $slip = $this->submitted(yeast: '1');
        $item = $slip->items()->where('material_id', $this->yeast->id)->sole();
        $this->assertTrue($item->isLarge());

        Livewire::actingAs($this->owner)->test(Show::class, ['count' => $slip])
            ->assertSeeText('أكثر من نصف المسجّل: خطأ كتابة؟')
            ->assertSeeText('الفرق أكبر من نصف المسجّل عند: خميرة. قد يكون خطأ كتابة')
            ->assertSeeHtml('الفرق أكبر من نصف المسجّل عند: خميرة. تُسجَّل حركات التسوية')
            ->assertDontSeeHtml('". الفرق')
            ->call('approve')
            ->assertSee('معتمد');
    }

    public function test_the_owner_rejects_from_the_count_page_with_a_reason(): void
    {
        $count = $this->submitted();

        Livewire::actingAs($this->owner)->test(Show::class, ['count' => $count])
            ->set('rejecting', true)
            ->set('rejectReason', 'خطأ')
            ->call('reject')
            ->assertHasErrors('rejectReason')
            ->set('rejectReason', 'فرق الخميرة كبير، أعيدوا العدّ')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertSee(['مرفوض', 'فرق الخميرة كبير']);

        $this->assertSame('10.000', $this->stock->balance($this->yeast));
    }

    public function test_an_owner_who_sent_the_count_is_shown_approving_it(): void
    {
        $count = $this->counts->start($this->owner, [$this->yeast->id]);
        $this->counts->record($this->owner, $count->items()->sole(), '9');
        $this->counts->submit($this->owner, $count);

        Livewire::actingAs($this->owner)->test(Show::class, ['count' => $count])
            ->assertSee('أنت من أرسل هذا الجرد')
            ->call('approve')
            ->assertSee('(وهو من أرسله)');
    }
}
