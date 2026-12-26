<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PayFrequency;
use App\Enums\PaymentStatus;
use App\Enums\PayrollStatus;
use App\Enums\PriceType;
use App\Enums\ProductionBatchStatus;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Services\AdvanceService;
use App\Services\DashboardService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReportService;
use App\Services\InstitutionStatementService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PayrollCalculator;
use App\Services\PriceService;
use App\Services\ProductionReportService;
use App\Services\StockService;
use App\Services\SupplierPaymentService;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * The demo's months: built through the real services, they must leave the
 * bakery consistent, give the charts their history, show every case they
 * are meant to show, and never run on a real bakery's server.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    /** From the first of September, the month before last, to the 21st of November. */
    private const int DAYS = 82;

    private function seedTheMonths(): void
    {
        // A fixed evening: the last day is complete, and the months the same on every run.
        $this->travelTo(Carbon::parse('2026-11-21 22:30', 'Asia/Gaza'));
        $this->seed(DemoSeeder::class);
    }

    public function test_the_months_leave_a_consistent_bakery_with_every_case_to_show(): void
    {
        $this->seedTheMonths();

        // An account for every role, with the known password and no forced change.
        foreach (['owner' => DefaultRole::Owner, 'cashier' => DefaultRole::Cashier, 'cashier2' => DefaultRole::Cashier, 'accountant' => DefaultRole::Accountant, 'monitor' => DefaultRole::Monitor, 'baker' => DefaultRole::ProductionManager] as $username => $role) {
            $user = User::query()->where('username', $username)->sole();
            $this->assertTrue($user->hasRole($role), $username);
            $this->assertTrue(Hash::check(DemoSeeder::PASSWORD, $user->password), $username);
            $this->assertFalse($user->must_change_password);
        }

        $owner = User::query()->where('username', 'owner')->sole();

        // Busy days, every shift closed and counted.
        $this->assertGreaterThan(1000, Invoice::query()->where('type', InvoiceType::Direct)->count());
        $this->assertSame(0, Shift::query()->whereNull('closed_at')->count());
        $this->assertSame(self::DAYS * 2, Shift::count());

        // Counted every night after the opening count, each a little off at most.
        $counts = ProductCount::query()->orderBy('id')->get();
        $this->assertCount(self::DAYS + 1, $counts);
        $this->assertTrue($counts->first()->is_opening);
        $counts->each(fn (ProductCount $count) => $this->assertLessThanOrEqual(0, bccomp(ltrim($count->difference_kg, '-'), '1.5', 3), "Count of {$count->work_day->format('Y-m-d')}"));

        // The cases worth showing.
        $this->assertSame(1, ProductionBatch::query()->where('status', ProductionBatchStatus::Rejected)->count());
        $this->assertSame(1, Invoice::query()->where('type', InvoiceType::Direct)->where('status', InvoiceStatus::Cancelled)->count());
        $this->assertSame(1, Invoice::query()->where('discount', '>', 0)->count());
        $this->assertSame(1, Payment::query()->where('status', PaymentStatus::Rejected)->count());
        $this->assertSame(1, Payment::query()->where('status', PaymentStatus::Pending)->count());
        $this->assertSame(1, StockCount::count());
        $this->assertSame(1, Invoice::query()->where('type', InvoiceType::FlourService)->count());
        $this->assertSame(1, Shift::query()->whereColumn('closed_by', '!=', 'user_id')->whereNotNull('close_note')->count());
        $this->assertSame(['10.00'], $this->handoverShortfalls());
        $this->assertSame(1, bccomp(app(ProductionReportService::class)->report($owner, ReportPeriod::between(WorkDay::today()->subDays(6), WorkDay::today()))['losses']['unexplained'], '0', 3));

        // The routine weeks: some flour lost and some bread gone stale, as in any month.
        $october = app(ProductionReportService::class)->report($owner, ReportPeriod::between(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31')))['losses'];
        $this->assertSame([1, 1], [bccomp($october['unexplained'], '0', 3), bccomp($october['shelf'], '0', 3)]);

        // And now and then a drawer a little off, never enough to raise an alert.
        $this->assertGreaterThan(5, Shift::query()->where('difference', '!=', 0)->count());
        $this->assertSame(0, Shift::query()->whereRaw('ABS(difference) > 3.5')->count());

        $this->assertSame(1, Payment::query()->whereNotNull('order_id')->count());   // the kitchen's payment ahead

        // The morning the internet was down: its sales from the paper book, entered page after page into the shift, each at its own time.
        $pages = Invoice::query()->whereNotNull('paper_reference')->orderBy('number')->get();
        $this->assertGreaterThanOrEqual(3, $pages->count());
        $this->assertSame(range(1, $pages->count()), $pages->map(fn (Invoice $page): int => (int) $page->paper_reference)->all());
        $this->assertCount(1, $pages->pluck('shift_id')->unique());
        $pages->each(fn (Invoice $page) => $this->assertTrue($page->issued_at->lt($page->created_at), "Page {$page->paper_reference}"));
        $this->assertTimeOnlyMovesForward(Carbon::parse('2026-11-21 22:30', 'Asia/Gaza'));

        // Work ahead: tomorrow's and the day after's orders, one already being prepared.
        $this->assertSame(6, Order::query()->whereIn('status', OrderStatus::open())->count());
        $this->assertSame(1, Order::query()->where('status', OrderStatus::Preparing)->count());

        // The institutions pay every Thursday; only the shelter fell behind in the last week.
        $shelter = Customer::query()->where('name', 'مركز إيواء الأمل')->sole();
        $school = Customer::query()->where('name', 'مدرسة الشهداء')->sole();
        $kitchen = Customer::query()->where('name', 'تكية الخير')->sole();
        $this->assertGreaterThan(0, app(OrderService::class)->institutionDebt($shelter)['overdue_invoices']);
        $this->assertSame(0, app(OrderService::class)->institutionDebt($school)['overdue_invoices']);
        $this->assertSame(0, app(OrderService::class)->institutionDebt($kitchen)['overdue_invoices']);
        $this->assertSame(1, bccomp(app(PaymentService::class)->credit($school)['free'], '0', 2));
        // The school has a debt limit, with room for more orders.
        $room = app(OrderService::class)->creditUse($school)['room'];
        $this->assertNotNull($room);
        $this->assertSame(1, bccomp($room, '2000', 2));
        $this->assertNull($shelter->credit_limit);

        // The mill is paid each Monday for the week before: only its latest delivery is owed.
        $mill = Supplier::query()->where('name', 'مطحنة غزة الكبرى')->sole();
        $this->assertSame(Purchase::query()->where('supplier_id', $mill->id)->latest('id')->value('total'), app(SupplierPaymentService::class)->due($mill));

        // The charts' history: sales on every one of the last 30 days, two whole months of cost, the kilo sold at a profit.
        $dashboard = app(DashboardService::class);
        $this->assertSame([], array_values(array_filter($dashboard->salesByDay(30), fn (array $day): bool => $day['count'] === 0)));
        $months = array_slice($dashboard->costByMonth($owner), -2);
        $this->assertSame(['سبتمبر 2026', 'أكتوبر 2026'], array_column($months, 'label'));

        foreach ($months as $month) {
            $this->assertSame(-1, bccomp((string) $month['cost'], (string) $month['price'], 4), "{$month['label']}: the kilo costs more than it sells for");
        }

        // The bread's price, raised once at the start of last month.
        $prices = app(PriceService::class);
        $this->assertSame('5.50', $prices->current(PriceType::BreadPerKg, $this->bread(), Carbon::parse('2026-09-15 12:00'))?->value);
        $this->assertSame('6.00', $prices->current(PriceType::BreadPerKg, $this->bread())?->value);

        // The sponsor's initiative: baked three nights, given out, sold, a little stale; its report adds up.
        $initiative = Initiative::query()->sole();
        $report = app(InitiativeReportService::class)->report($initiative, null, WorkDay::today());
        $this->assertSame(['received' => '300.000', 'baked' => '180.000', 'given' => '135.000', 'sold' => '21.000', 'spoiled' => '2.000'], Arr::except($report['moved'], 'used'));
        $this->assertSame(['flour' => app(InitiativeBalanceService::class)->flourOf($initiative), 'bread' => '22.000'], $report['left']);
        $this->assertSame('52.50', $report['revenue']);

        // The workers: every kind of wage, weeks of attendance, their payrolls paid but the last week's.
        $this->assertSame(6, Worker::count());
        $this->assertSame(['2026-11-14'], Payroll::query()->where('status', PayrollStatus::Approved)->pluck('period_from')->map->toDateString()->all());
        $this->assertSame(11, Payroll::query()->where('status', PayrollStatus::Paid)->where('frequency', 'weekly')->count());
        $monthly = Payroll::query()->where('frequency', 'monthly')->orderBy('period_from')->get();
        $this->assertSame(
            [[PayrollStatus::Paid, '2026-09-01', '1800.00'], [PayrollStatus::Paid, '2026-10-01', '1800.00']],
            $monthly->map(fn (Payroll $payroll): array => [$payroll->status, $payroll->period_from->toDateString(), $payroll->total_net])->all(),
        );
        $this->assertSame(13, Expense::query()->standing()->whereNotNull('payroll_id')->count());
        $kneader = Worker::query()->where('job', 'عجّان')->sole();
        $this->assertSame('100.00', app(AdvanceService::class)->outstandingOf($kneader));
        $this->assertSame(1, WorkerAdjustment::query()->whereNotNull('cancelled_at')->count());

        // The bakery's other spending: one from a drawer, one from the initiative's money, one entered twice.
        $this->assertSame(1, Expense::query()->standing()->whereNotNull('shift_id')->count());
        $this->assertSame(1, Expense::query()->standing()->whereNotNull('initiative_id')->count());
        $this->assertSame(1, Expense::query()->whereNotNull('cancelled_at')->count());

        // This week's draft works out, with the kneader's deduction in it.
        $draft = collect(app(PayrollCalculator::class)->calculate(PayFrequency::Weekly, Carbon::parse('2026-11-21')->toImmutable(), Carbon::parse('2026-11-27')->toImmutable()));
        $this->assertSame('20.00', $draft->first(fn ($line) => $line->worker->is($kneader))?->deductions);

        // No material went below zero.
        foreach (Material::all() as $material) {
            $this->assertGreaterThanOrEqual(0, bccomp(app(StockService::class)->balance($material), '0', 3), "{$material->name} went below zero");
        }

        // Every institution's statement ends where its debt and credit say.
        $statements = app(InstitutionStatementService::class);

        foreach (Customer::query()->where('type', 'institution')->get() as $institution) {
            $period = $statements->period('2026-01-01', '2026-11-21');
            $closing = $statements->statement($institution, $period['from'], $period['to'])['closing'];
            $owesLessCredit = bcsub(app(OrderService::class)->institutionDebt($institution)['owed'], app(PaymentService::class)->credit($institution)['available'], 2);

            $this->assertSame($owesLessCredit, $closing, $institution->name);
        }
    }

    /** The demo is reseeded at any hour: before dawn, mid-baking, between two shifts. */
    #[TestWith(['2026-11-21 02:00'])]
    #[TestWith(['2026-11-21 05:00'])]
    #[TestWith(['2026-11-21 14:02'])]
    public function test_whatever_the_hour_nothing_happens_out_of_order_or_after_now(string $now): void
    {
        $this->travelTo(Carbon::parse($now, 'Asia/Gaza'));
        $this->seed(DemoSeeder::class);

        $this->assertTimeOnlyMovesForward(Carbon::parse($now, 'Asia/Gaza'));
        $this->assertSame(1, Payment::query()->where('status', PaymentStatus::Pending)->count());
        $this->assertGreaterThan(0, Order::query()->whereIn('status', OrderStatus::open())->count());
    }

    /**
     * Each time a cashier counted less than the shift before left in the drawer.
     *
     * @return list<string>
     */
    private function handoverShortfalls(): array
    {
        $shifts = Shift::query()->orderBy('opened_at')->get();

        return $shifts->skip(1)->values()
            ->map(fn (Shift $shift, int $index): string => bcsub($shifts[$index]->cash_left, $shift->opening_cash, 2))
            ->reject(fn (string $missing): bool => bccomp($missing, '0', 2) === 0)
            ->values()
            ->all();
    }

    private function bread(): Product
    {
        return Product::query()->orderBy('id')->firstOrFail();
    }

    private function assertTimeOnlyMovesForward(Carbon $now): void
    {
        $this->assertSame(0, Invoice::query()->whereColumn('cancelled_at', '<', 'issued_at')->count());

        foreach ([
            // A page of the paper book is issued at its own time but numbered when entered: its entry moves forward.
            'invoices' => Invoice::query()->orderBy('number')->get()->map(fn (Invoice $invoice): Carbon => $invoice->paper_reference !== null ? $invoice->created_at : $invoice->issued_at),
            'activity log' => Activity::query()->orderBy('id')->pluck('created_at'),
            'batches' => ProductionBatch::query()->orderBy('id')->pluck('produced_at'),
        ] as $what => $moments) {
            $times = $moments->map(fn (Carbon $moment): int => $moment->getTimestamp());

            $this->assertSame($times->sort()->values()->all(), $times->all(), "{$what}: out of order");
            $this->assertLessThanOrEqual($now->getTimestamp(), $times->last(), "{$what}: after now");
        }
    }

    public function test_it_never_runs_on_a_real_bakerys_server(): void
    {
        $this->app['env'] = 'production';
        config(['app.demo' => false]);

        // Called directly: in production `db:seed` would first ask for confirmation.
        $this->expectException(RuntimeException::class);
        app(DemoSeeder::class)->run();
    }
}
