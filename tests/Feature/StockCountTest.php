<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\StockCountStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\StockCounts\Index;
use App\Livewire\StockCounts\Show;
use App\Models\Activity;
use App\Models\Material;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\StockCountService;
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

class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Material $yeast;

    private Material $salt;

    private StockCountService $counts;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create(['name' => 'المحاسب'])->assignRole(DefaultRole::Accountant);
        $materials = app(MaterialService::class);
        $this->yeast = $materials->create($this->accountant, 'خميرة', 'kg', '0');
        $this->salt = $materials->create($this->accountant, 'ملح', 'kg', '0');
        $this->counts = app(StockCountService::class);
        $this->stock = app(StockService::class);

        $this->stock->record($this->yeast, StockDirection::In, '10', StockMovementType::Purchase, $this->accountant);
    }

    private function item(StockCount $count, Material $material): StockCountItem
    {
        return $count->items()->where('material_id', $material->id)->sole();
    }

    public function test_a_count_starts_with_every_active_material_by_default(): void
    {
        app(MaterialService::class)->setActive($this->accountant, $this->salt, false);

        $count = $this->counts->start($this->accountant);

        $this->assertSame(StockCountStatus::Draft, $count->status);
        $this->assertEqualsCanonicalizing([Material::flour()->id, $this->yeast->id], $count->items()->pluck('material_id')->all());
        $this->assertSame(1, Activity::where('description', ActivityDescription::StockCountStarted->value)->count());
    }

    public function test_a_count_may_cover_only_some_materials(): void
    {
        $count = $this->counts->start($this->accountant, [$this->yeast->id]);

        $this->assertSame([$this->yeast->id], $count->items()->pluck('material_id')->all());
    }

    public function test_the_recorded_balance_is_taken_when_the_real_quantity_is_entered(): void
    {
        $count = $this->counts->start($this->accountant);

        $item = $this->counts->record($this->accountant, $this->item($count, $this->yeast), '٨٫٥');
        $this->assertSame('8.500', $item->actual_qty);
        $this->assertSame('10.000', $item->system_qty);
        $this->assertSame('-1.500', $item->difference());

        // The bakery keeps working: a later purchase does not change this line's difference...
        $this->stock->record($this->yeast, StockDirection::In, '5', StockMovementType::Purchase, $this->accountant);
        $this->assertSame('-1.500', $item->fresh()->difference());

        // ...unless it is counted again, which takes both anew.
        $item = $this->counts->record($this->accountant, $item, '14');
        $this->assertSame('15.000', $item->system_qty);
        $this->assertSame('-1.000', $item->difference());
    }

    public function test_only_one_count_is_open_at_a_time(): void
    {
        $this->counts->start($this->accountant);

        try {
            $this->counts->start($this->accountant, [$this->salt->id]);
            $this->fail('Two counts were open at once.');
        } catch (ValidationException) {
        }

        // The database holds it too.
        $this->expectException(QueryException::class);
        DB::table('stock_counts')->insert(['status' => 'draft', 'started_by' => $this->accountant->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_count_is_sent_once_everything_is_counted_and_then_frozen(): void
    {
        $count = $this->counts->start($this->accountant, [$this->yeast->id, $this->salt->id]);
        $this->counts->record($this->accountant, $this->item($count, $this->yeast), '10');

        try {
            $this->counts->submit($this->accountant, $count);
            $this->fail('A count was sent with a material not counted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('بقي 1', $exception->errors()['count'][0]);
        }

        $this->counts->record($this->accountant, $this->item($count, $this->salt), '0');
        $count = $this->counts->submit($this->accountant, $count);

        $this->assertSame(StockCountStatus::Submitted, $count->status);
        $this->assertSame($this->accountant->id, $count->submitted_by);

        try {
            $this->counts->record($this->accountant, $this->item($count, $this->salt), '3');
            $this->fail('A sent count changed.');
        } catch (ValidationException) {
        }

        $this->expectException(QueryException::class);
        DB::table('stock_count_items')->where('id', $this->item($count, $this->salt)->id)->update(['actual_qty' => '3']);
    }

    public function test_a_draft_is_cancelled_with_a_reason_and_another_may_start(): void
    {
        $count = $this->counts->start($this->accountant);

        try {
            $this->counts->cancel($this->accountant, $count, 'خطأ');
            $this->fail('Cancelled without a proper reason.');
        } catch (ValidationException) {
        }

        $count = $this->counts->cancel($this->accountant, $count, 'بدأنا قبل وصول البضاعة');
        $this->assertSame(StockCountStatus::Cancelled, $count->status);
        $this->assertSame('10.000', $this->stock->balance($this->yeast));   // nothing moved

        $this->assertSame(StockCountStatus::Draft, $this->counts->start($this->accountant)->status);

        $this->expectException(QueryException::class);
        DB::table('stock_counts')->where('id', $count->id)->update(['status' => 'draft']);
    }

    public function test_bad_quantities_and_strangers_are_refused(): void
    {
        $count = $this->counts->start($this->accountant);

        foreach (['-1', 'abc', '1.2345', ''] as $actual) {
            try {
                $this->counts->record($this->accountant, $this->item($count, $this->yeast), $actual);
                $this->fail("Accepted «{$actual}».");
            } catch (ValidationException) {
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->counts->record(User::factory()->create()->assignRole(DefaultRole::Cashier), $this->item($count, $this->yeast), '1');
    }

    public function test_the_last_purchase_price_values_the_differences(): void
    {
        $supplier = Supplier::factory()->create();
        $purchases = app(PurchaseService::class);
        $purchases->record($this->accountant, $supplier, today()->toDateString(), [['material_id' => $this->yeast->id, 'quantity' => '10', 'total' => '80']], (string) Str::uuid());
        $purchases->record($this->accountant, $supplier, today()->toDateString(), [['material_id' => $this->yeast->id, 'quantity' => '10', 'total' => '90']], (string) Str::uuid());

        $this->assertSame([$this->yeast->id => '9.0000'], $this->counts->lastPrices([$this->yeast->id, $this->salt->id]));
    }

    public function test_the_screens_start_count_and_send(): void
    {
        $this->actingAs($this->accountant);

        Livewire::test(Index::class)
            ->call('selectNone')
            ->call('start')
            ->assertHasErrors('materialIds')
            ->set('materialIds', [(string) $this->yeast->id])
            ->call('start')
            ->assertRedirect(route('stock-counts.show', StockCount::query()->sole()));

        $count = StockCount::query()->sole();
        $item = $this->item($count, $this->yeast);

        Livewire::test(Index::class)->assertSee("الجرد #{$count->id}")->assertDontSee('بدء الجرد');

        Livewire::test(Show::class, ['count' => $count])
            ->set("actual.{$item->id}", 'abc')
            ->call('record', $item->id)
            ->assertHasErrors("actual.{$item->id}")
            ->set("actual.{$item->id}", '7')
            ->call('record', $item->id)
            ->assertHasNoErrors()
            ->assertSee('-3')
            ->call('submit')
            ->assertSee('بانتظار الاعتماد');

        $this->assertSame(StockCountStatus::Submitted, $count->fresh()->status);
    }

    public function test_a_line_of_another_count_cannot_be_touched_from_this_page(): void
    {
        $count = $this->counts->start($this->accountant, [$this->yeast->id]);
        $this->counts->cancel($this->accountant, $count, 'بدأنا قبل وصول البضاعة');
        $other = $this->counts->start($this->accountant, [$this->yeast->id]);

        $this->actingAs($this->accountant);

        Livewire::test(Show::class, ['count' => $count])
            ->set('actual.'.$this->item($other, $this->yeast)->id, '1')
            ->call('record', $this->item($other, $this->yeast)->id)
            ->assertNotFound();

        $this->assertNull($this->item($other, $this->yeast)->actual_qty);
    }

    public function test_who_sees_the_counts(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Owner))->get(route('stock-counts.index'))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))->get(route('stock-counts.index'))->assertForbidden();
    }
}
