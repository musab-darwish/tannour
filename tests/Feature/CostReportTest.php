<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Reports\Cost;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FlourDeposit;
use App\Models\FlourWithdrawal;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\User;
use App\Services\CostReportService;
use App\Services\StockService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The cost of a kilo: the bakery's own flour over the bakery's own bread,
 * the other materials and the expenses over all the bread; customers' and
 * initiatives' flour costing the bakery nothing; losses kept apart.
 */
class CostReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Material $flour;

    private Material $salt;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->flour = Material::flour();
        $this->salt = Material::factory()->create(['name' => 'ملح']);

        // Average costs: flour 2.00 a kilo, salt 2.00 a kilo.
        $this->buy($this->flour, '1000', '2000.00');
        $this->buy($this->salt, '10', '20.00');
    }

    private function buy(Material $material, string $quantity, string $total): void
    {
        $purchase = Purchase::factory()->create(['total' => $total, 'purchased_on' => '2026-11-01', 'status' => InvoiceStatus::Unpaid]);
        $purchase->items()->create(['material_id' => $material->id, 'quantity' => $quantity, 'unit_price' => bcdiv($total, $quantity, 4), 'total' => $total]);
    }

    private function expense(string $category, string $amount, string $day, array $extra = []): void
    {
        Expense::create([
            'expense_category_id' => ExpenseCategory::query()->where('name', $category)->value('id'),
            'amount' => $amount, 'spent_on' => $day, 'method' => SupplierPaymentMethod::OtherCash,
            'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(), ...$extra,
        ]);
    }

    /** The week of 12–18 November: a bakery batch, an initiative's batch, a customer's bread, rent. */
    private function bakeTheWeek(): void
    {
        $batch = ProductionBatch::factory()->create(['flour_kg' => '100.000', 'bread_kg' => '120.000', 'waste_kg' => '0.000', 'bread_ratio' => '1.200', 'produced_at' => '2026-11-16 07:00']);
        $batch->materials()->create(['material_id' => $this->salt->id, 'quantity' => '2.000']);
        $initiative = Initiative::factory()->create();
        ProductionBatch::factory()->create(['flour_kg' => '50.000', 'bread_kg' => '60.000', 'waste_kg' => '0.000', 'bread_ratio' => '1.200', 'produced_at' => '2026-11-16 08:00', 'initiative_id' => $initiative->id]);

        // A customer takes 24 kg of bread from flour paid at 1.2: 20 kg of flour.
        $deposit = FlourDeposit::factory()->active()->create(['bread_ratio' => '1.200', 'bread_kg_entitled' => '30.000', 'bread_kg_remaining' => '6.000']);
        FlourWithdrawal::create(['flour_deposit_id' => $deposit->id, 'bread_kg' => '24.000', 'user_id' => $this->owner->id, 'request_token' => (string) Str::uuid()]);

        $this->expense('إيجار', '360.00', '2026-11-15');
        // An initiative's money, and a cancelled expense: neither is the bakery's cost.
        $this->expense('أخرى', '100.00', '2026-11-15', ['initiative_id' => $initiative->id]);
        $this->expense('صيانة', '999.00', '2026-11-15', ['cancelled_at' => '2026-11-15 12:00', 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'سُجّل خطأ']);
    }

    private function report(string $from = '2026-11-12', string $to = '2026-11-18', ?User $by = null): array
    {
        return app(CostReportService::class)->report($by ?? $this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_the_flour_falls_on_the_bakerys_bread_and_the_rest_on_all_the_bread(): void
    {
        $this->bakeTheWeek();

        $report = $this->report();

        $this->assertSame(['all' => '180.000', 'bakery' => '96.000', 'initiatives' => '60.000', 'customers' => '24.000'], $report['bread']);
        // 100 kg baked from the bakery's batches, less the customer's 20: 80 kg × 2.00 over 96 kg.
        $this->assertSame(['bakery_kg' => '80.000', 'cost_per_kg' => '2.0000', 'cost' => '160.00', 'per_kilo' => '1.6667'], $report['flour']);
        // Salt 2 kg × 2.00, and the rent: 364 over 180 kg.
        $this->assertSame(['materials_cost' => '4.00', 'expenses_total' => '360.00', 'total' => '364.00', 'per_kilo' => '2.0222'], collect($report['shared'])->only(['materials_cost', 'expenses_total', 'total', 'per_kilo'])->all());
        $this->assertSame('3.6889', $report['per_kilo']);
        $this->assertSame([], $report['unknown_costs']);
    }

    public function test_the_selling_price_against_the_cost_and_the_period_account(): void
    {
        $this->bakeTheWeek();
        // 2 kg at 6.00, issued in the week (the customer's deposit brought a 50.00 baking fee).
        Invoice::factory()->withItem()->create(['issued_at' => '2026-11-17 09:00']);
        // Losses: 1 kg of salt spoiled, 0.5 kg of flour found short.
        app(StockService::class)->record($this->salt, StockDirection::Out, '1', StockMovementType::Damage, $this->owner, mayGoBelowZero: true);
        app(StockService::class)->record($this->flour, StockDirection::Out, '0.5', StockMovementType::StockCount, $this->owner, mayGoBelowZero: true);

        $report = $this->report();

        $this->assertSame(['kg' => '2.000', 'total' => '12.00', 'price' => '6.0000', 'margin' => '2.3111', 'margin_percent' => '38.5'], $report['price']);
        $this->assertSame(
            ['bread_sales' => '12.00', 'flour_service' => '50.00', 'revenue' => '62.00', 'flour' => '160.00', 'materials' => '4.00', 'expenses' => '360.00', 'damaged' => '2.00', 'count_short' => '1.00', 'profit' => '-465.00'],
            $report['account'],
        );
    }

    public function test_a_material_never_bought_is_named(): void
    {
        $yeast = Material::factory()->create(['name' => 'خميرة']);
        $batch = ProductionBatch::factory()->create(['produced_at' => '2026-11-17 07:00']);
        $batch->materials()->create(['material_id' => $yeast->id, 'quantity' => '0.500']);

        $report = $this->report('2026-11-17', '2026-11-17');

        $this->assertSame(['خميرة'], $report['unknown_costs']);
    }

    /**
     * The expenses and the wages count on the day they are paid, so only
     * whole months that are over add up fairly; any other period says so.
     */
    public function test_a_period_that_is_not_whole_months_that_are_over_carries_a_note(): void
    {
        foreach ([
            'a month' => ['2026-10-01', '2026-10-31', true],
            'two months' => ['2026-09-01', '2026-10-31', true],
            'a day' => ['2026-11-17', '2026-11-17', false],
            'this month so far' => ['2026-11-01', '2026-11-18', false],
            'this month, not over yet' => ['2026-11-01', '2026-11-30', false],
            'not from the 1st' => ['2026-10-02', '2026-10-31', false],
            'to the middle of a month' => ['2026-10-01', '2026-11-15', false],
        ] as $case => [$from, $to, $whole]) {
            $this->assertSame($whole, $this->report($from, $to)['whole_months'], $case);
        }

        $note = 'الفترة التي ليست أشهراً كاملة';

        Livewire::actingAs($this->owner)->test(Cost::class)
            ->set('from', '2026-11-01')->set('to', '2026-11-18')->assertSee($note)
            ->set('from', '2026-10-01')->set('to', '2026-10-31')->assertDontSee($note);

        $this->actingAs($this->owner)
            ->get(route('reports.cost.print', ['from' => '2026-11-01', 'to' => '2026-11-18']))
            ->assertSee($note);
    }

    public function test_the_screen_and_its_print_page_show_the_report_and_the_tab_only_to_who_sees_profits(): void
    {
        $this->bakeTheWeek();

        Livewire::actingAs($this->owner)->test(Cost::class)
            ->set('from', '2026-11-12')->set('to', '2026-11-18')
            ->assertSee('كيف حُسبت تكلفة الكيلو')
            ->assertSee('التكلفة والربح');

        $this->actingAs($this->owner)
            ->get(route('reports.cost.print', ['from' => '2026-11-12', 'to' => '2026-11-18']))
            ->assertOk()
            ->assertSee('تكلفة الكيلو والربح')
            ->assertSee('3.69 شيكل');

        // Allowed to see reports, not profits: no tab, no page.
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(Permission::ViewReports->value);
        $this->actingAs($clerk)->get(route('reports.sales'))->assertOk()->assertDontSee('التكلفة والربح');
        $this->actingAs($clerk)->get(route('reports.cost'))->assertForbidden();
        $this->actingAs($clerk)->get(route('reports.cost.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(CostReportService::class)->report($clerk, ReportPeriod::fromInput(null, null));
    }
}
