<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\ProductionBatchStatus;
use App\Enums\SupplierPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\CostReportService;
use App\Services\DashboardService;
use App\Support\Money;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The dashboard's two charts: sales by working day, and the cost of a
 * kilo against its price by month, kept for the day.
 */
class DashboardChartTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026, before dawn: still the 17th's working day.
        $this->travelTo('2026-11-18 03:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
    }

    /** A month whose kilo cost the expense over 100 kg of bread, and sold 10 kg at 6.00. */
    private function month(string $month, string $expense): void
    {
        ProductionBatch::factory()->create([
            'produced_at' => "{$month}-10 07:00", 'flour_kg' => '100.000', 'bread_kg' => '100.000', 'waste_kg' => '0.000',
            'status' => ProductionBatchStatus::Verified, 'decided_at' => "{$month}-10 08:00", 'decided_by' => $this->owner->id,
        ]);
        Expense::create([
            'expense_category_id' => ExpenseCategory::query()->where('name', 'إيجار')->value('id'),
            'amount' => $expense, 'spent_on' => "{$month}-05", 'method' => SupplierPaymentMethod::OtherCash,
            'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(),
        ]);
        $invoice = Invoice::factory()->create(['issued_at' => "{$month}-12 08:00", 'subtotal' => '60.00', 'total' => '60.00', 'paid' => '60.00']);
        $invoice->items()->create(['kind' => 'product', 'description' => 'خبز', 'quantity' => '10.000', 'unit' => 'kg', 'unit_price' => '6.00', 'total' => '60.00']);
    }

    public function test_sales_go_by_working_day_with_the_empty_days_and_today_last(): void
    {
        Invoice::factory()->create(['issued_at' => '2026-11-17 05:00', 'total' => '30.00', 'subtotal' => '30.00', 'paid' => '30.00']);
        // 3:30 on the 17th belongs to the 16th.
        Invoice::factory()->create(['issued_at' => '2026-11-17 03:30', 'total' => '20.00', 'subtotal' => '20.00', 'paid' => '20.00']);
        Invoice::factory()->create(['issued_at' => '2026-11-16 09:00', 'status' => InvoiceStatus::Cancelled, 'cancelled_at' => '2026-11-16 10:00', 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'خطأ']);
        // Before the 30 days.
        Invoice::factory()->create(['issued_at' => '2026-10-18 09:00']);
        // An institution's delivery: beside the shop's sales, not in them.
        Invoice::factory()->forInstitution()->create(['issued_at' => '2026-11-16 08:00', 'total' => '500.00', 'subtotal' => '500.00']);

        $days = app(DashboardService::class)->salesByDay();

        $this->assertCount(30, $days);
        $this->assertSame('2026-10-19', $days[0]['day']->toDateString());
        $this->assertSame(['2026-11-17', 1, '30.00', true], [$days[29]['day']->toDateString(), $days[29]['count'], $days[29]['total'], $days[29]['today']]);
        $this->assertSame(['2026-11-16', 1, '20.00', '500.00', false], [$days[28]['day']->toDateString(), $days[28]['count'], $days[28]['total'], $days[28]['institutions'], $days[28]['today']]);
        $this->assertSame([0, '0.00', '0.00'], [$days[10]['count'], $days[10]['total'], $days[10]['institutions']]);
        $this->assertSame('0.00', $days[29]['institutions']);
    }

    public function test_each_month_is_its_cost_report_kept_until_the_next_working_day(): void
    {
        $this->month('2026-09', '100.00');
        $this->month('2026-10', '150.00');

        $months = app(DashboardService::class)->costByMonth($this->owner);

        $this->assertCount(6, $months);
        $this->assertSame(['2026-05-01', 'مايو 2026', null, null], [$months[0]['from'], $months[0]['label'], $months[0]['cost'], $months[0]['price']]);
        $october = app(CostReportService::class)->report($this->owner, ReportPeriod::fromInput('2026-10-01', '2026-10-31'));
        $this->assertSame(['2026-10-01', '2026-10-31', 'أكتوبر 2026', $october['per_kilo'], '6.0000'], array_values($months[5]));
        $this->assertSame('1.5000', $months[5]['cost']);
        $this->assertSame('1.0000', $months[4]['cost']);

        // Recorded late: the chart keeps the day's figures...
        $this->month('2026-08', '80.00');
        $this->assertNull(app(DashboardService::class)->costByMonth($this->owner)[3]['cost']);

        // ...until the next working day starts.
        $this->travelTo('2026-11-18 04:00');
        $this->assertSame('0.8000', app(DashboardService::class)->costByMonth($this->owner)[3]['cost']);
    }

    public function test_the_months_are_only_for_who_sees_profits(): void
    {
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(Permission::findOrCreate('reports.view'));

        $this->expectException(AuthorizationException::class);
        app(DashboardService::class)->costByMonth($clerk);
    }

    public function test_the_home_page_shows_the_sales_chart_to_who_sees_figures_and_the_cost_chart_to_who_sees_profits(): void
    {
        Invoice::factory()->create(['issued_at' => '2026-11-17 05:00', 'total' => '30.00', 'subtotal' => '30.00', 'paid' => '30.00']);
        $this->month('2026-10', '150.00');

        // One month is not a trend.
        $this->actingAs($this->owner)->get(route('home'))
            ->assertOk()
            ->assertSee('مبيعات المحل، آخر 30 يوماً')
            ->assertSee('اليوم حتى الآن · فاتورة واحدة')
            ->assertDontSee('وسُلّم للمؤسسات')
            ->assertSee('يظهر بعد شهرين كاملين من التسجيل');

        Invoice::factory()->forInstitution()->create(['issued_at' => '2026-11-17 07:00', 'total' => '500.00', 'subtotal' => '500.00']);
        $this->actingAs($this->owner)->get(route('home'))
            ->assertSee('اليوم حتى الآن · فاتورة واحدة · وسُلّم للمؤسسات 500.00 ₪')
            ->assertSeeText('وسُلّم للمؤسسات '.Money::display('500.00'));

        $this->month('2026-09', '100.00');
        $this->travelTo('2026-11-18 04:00');

        $this->actingAs($this->owner)->get(route('home'))
            ->assertSee('تكلفة الكيلو وسعر بيعه، آخر 6 أشهر')
            ->assertDontSee('يظهر بعد شهرين كاملين من التسجيل')
            ->assertSee('ربح 4.50 ₪ للكيلو')
            ->assertSee('الأرقام شهراً بشهر')
            ->assertSee('href="'.e(route('reports.cost', ['from' => '2026-10-01', 'to' => '2026-10-31'])).'"', escape: false);

        // Cancelling invoices shows the day's figures, not the profits.
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(Permission::findOrCreate('invoices.cancel'));
        $this->actingAs($clerk)->get(route('home'))
            ->assertSee('مبيعات المحل، آخر 30 يوماً')
            ->assertDontSee('تكلفة الكيلو وسعر بيعه');

        // No figures, no charts.
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))->get(route('home'))
            ->assertDontSee('مبيعات المحل، آخر 30 يوماً');
    }
}
