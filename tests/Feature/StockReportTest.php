<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\StockCountStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Reports\Stock;
use App\Models\Initiative;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\StockCount;
use App\Models\User;
use App\Services\StockReportService;
use App\Services\StockService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The stock report: each material's movements netted with their own
 * cancellations between an opening balance from before the period and a
 * closing one that matches the stock screen; whose flour was baked; what
 * the counts found; and values only for whoever may see costs.
 */
class StockReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Material $salt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->salt = Material::factory()->create(['name' => 'ملح']);
    }

    /** A movement of $quantity recorded at $at. */
    private function move(Material $material, string $at, StockDirection $direction, string $quantity, StockMovementType $type): void
    {
        $this->travelTo($at);
        app(StockService::class)->record($material, $direction, $quantity, $type, $this->owner, mayGoBelowZero: true);
        $this->travelTo('2026-11-18 10:00');
    }

    private function report(User $by, string $from, string $to): array
    {
        return app(StockReportService::class)->report($by, ReportPeriod::fromInput($from, $to));
    }

    /** A purchase of $quantity of the salt for $total, so the salt has a cost. */
    private function buySalt(string $quantity, string $total): void
    {
        $purchase = Purchase::factory()->create(['total' => $total, 'purchased_on' => '2026-11-01', 'status' => InvoiceStatus::Unpaid]);
        $purchase->items()->create(['material_id' => $this->salt->id, 'quantity' => $quantity, 'unit_price' => bcdiv($total, $quantity, 4), 'total' => $total]);
    }

    public function test_movements_are_netted_with_their_cancellations_between_opening_and_closing(): void
    {
        $this->move($this->salt, '2026-11-15 09:00', StockDirection::In, '20', StockMovementType::Purchase);   // before: opening
        $this->move($this->salt, '2026-11-16 09:00', StockDirection::In, '10', StockMovementType::Purchase);
        $this->move($this->salt, '2026-11-16 11:00', StockDirection::Out, '4', StockMovementType::PurchaseCancelled);
        $this->move($this->salt, '2026-11-17 07:00', StockDirection::Out, '6', StockMovementType::Production);
        $this->move($this->salt, '2026-11-17 08:00', StockDirection::In, '1', StockMovementType::ProductionReturn);
        $this->move($this->salt, '2026-11-17 09:00', StockDirection::Out, '0.5', StockMovementType::Damage);
        $this->move($this->salt, '2026-11-17 10:00', StockDirection::Out, '0.25', StockMovementType::StockCount);
        // 3 am on the 19th is still the 18th's working day; 4 am on the 19th is not.
        $this->move($this->salt, '2026-11-19 03:00', StockDirection::In, '2', StockMovementType::Purchase);
        $this->move($this->salt, '2026-11-19 04:00', StockDirection::In, '100', StockMovementType::Purchase);

        [$row] = $this->report($this->owner, '2026-11-16', '2026-11-18')['materials'];

        $this->assertSame('20.000', $row['opening']);
        $this->assertSame(
            ['purchased' => '8.000', 'deposited' => '0.000', 'donated' => '0.000', 'baked' => '5.000', 'damaged' => '0.500', 'counted' => '-0.250'],
            $row['kinds'],
        );
        $this->assertSame('22.250', $row['closing']);
    }

    public function test_flour_shows_where_it_came_from_and_whose_was_baked(): void
    {
        $flour = Material::flour();
        $kitchen = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $this->move($flour, '2026-11-17 08:00', StockDirection::In, '500', StockMovementType::Purchase);
        $this->move($flour, '2026-11-17 08:30', StockDirection::In, '50', StockMovementType::FlourDeposit);
        $this->move($flour, '2026-11-17 08:40', StockDirection::In, '80', StockMovementType::Donation);

        ProductionBatch::factory()->create(['flour_kg' => '100.000', 'produced_at' => '2026-11-17 09:00']);
        ProductionBatch::factory()->create(['flour_kg' => '30.000', 'produced_at' => '2026-11-17 10:00', 'initiative_id' => $kitchen->id]);
        ProductionBatch::factory()->create([
            'flour_kg' => '999.000', 'produced_at' => '2026-11-17 11:00', 'status' => ProductionBatchStatus::Rejected,
            'decided_at' => '2026-11-17 12:00', 'decided_by' => $this->owner->id, 'decision_note' => 'خطأ',
        ]);

        $flourReport = $this->report($this->owner, '2026-11-17', '2026-11-17')['flour'];

        $this->assertSame(['purchased' => '500.000', 'deposited' => '50.000', 'donated' => '80.000'], $flourReport['came']);
        $this->assertSame([['label' => 'طحين المخبز', 'kg' => '100.000'], ['label' => 'مبادرة: خبز الشتاء', 'kg' => '30.000']], $flourReport['baked']);
        $this->assertSame('130.000', $flourReport['baked_total']);
    }

    public function test_counts_show_their_differences_and_values_need_the_right_to_see_costs(): void
    {
        $this->buySalt('10', '20.00');
        $this->move($this->salt, '2026-11-17 08:00', StockDirection::In, '10', StockMovementType::Purchase);

        $count = StockCount::factory()->create(['started_by' => $this->owner->id]);
        $count->items()->create(['material_id' => $this->salt->id, 'actual_qty' => '9.500', 'system_qty' => '10.000', 'counted_at' => '2026-11-17 09:00', 'counted_by' => $this->owner->id]);
        $count->update([
            'status' => StockCountStatus::Approved, 'submitted_at' => '2026-11-17 09:30', 'submitted_by' => $this->owner->id,
            'decided_at' => '2026-11-17 10:00', 'decided_by' => $this->owner->id,
        ]);

        $report = $this->report($this->owner, '2026-11-17', '2026-11-17');
        [$found] = $report['counts'];
        $this->assertSame([['difference' => '-0.500', 'value' => '-1.00']], array_map(fn (array $line): array => ['difference' => $line['difference'], 'value' => $line['value']], $found['differences']));
        $this->assertSame('20.00', $report['value']);
        $this->assertSame('20.00', $report['materials'][0]['value']);

        // Allowed to see reports, not costs: quantities only.
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(Permission::ViewReports->value);
        $plain = $this->report($clerk, '2026-11-17', '2026-11-17');
        $this->assertFalse($plain['sees_costs']);
        $this->assertNull($plain['value']);
        $this->assertNull($plain['materials'][0]['value']);
        $this->assertNull($plain['counts'][0]['differences'][0]['value']);
    }

    public function test_a_negative_balance_is_flagged_even_without_movement_in_the_period(): void
    {
        $this->move($this->salt, '2026-11-01 09:00', StockDirection::Out, '3', StockMovementType::Production);

        $report = $this->report($this->owner, '2026-11-18', '2026-11-18');

        $this->assertSame([], $report['materials']);
        $this->assertSame([['name' => 'ملح', 'balance' => '-3.000']], array_map(fn (array $line): array => ['name' => $line['material']->name, 'balance' => $line['balance']], $report['negative']));
    }

    public function test_the_screen_and_its_print_page_show_the_report(): void
    {
        $this->move($this->salt, '2026-11-18 08:00', StockDirection::In, '12.5', StockMovementType::Purchase);

        Livewire::actingAs($this->owner)->test(Stock::class)
            ->assertSee('حركة المواد')
            ->assertSee('ملح')
            ->assertSee('دخل: مشتريات');

        $this->actingAs($this->owner)
            ->get(route('reports.stock.print', ['from' => '2026-11-18', 'to' => '2026-11-18']))
            ->assertOk()
            ->assertSee('تقرير المخزون')
            ->assertSee('12.5');
    }

    public function test_only_who_may_see_reports_gets_it(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $this->actingAs($accountant)->get(route('reports.stock'))->assertForbidden();
        $this->actingAs($accountant)->get(route('reports.stock.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(StockReportService::class)->report($accountant, ReportPeriod::fromInput(null, null));
    }
}
