<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProductionBatchStatus;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\StockCount;
use App\Models\User;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReportService;
use App\Services\InstitutionStatementService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Support\WorkDay;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * The demo week: built through the real services, it must leave the
 * bakery consistent, show every case it is meant to show, and never run on
 * a real bakery's server.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedTheWeek(): void
    {
        // A fixed evening: the last day is complete, and the week the same on every run.
        $this->travelTo(Carbon::parse('2026-11-21 22:30', 'Asia/Gaza'));
        $this->seed(DemoSeeder::class);
    }

    public function test_the_week_leaves_a_consistent_bakery_with_every_case_to_show(): void
    {
        $this->seedTheWeek();

        // An account for every role, with the known password and no forced change.
        foreach (['owner' => DefaultRole::Owner, 'cashier' => DefaultRole::Cashier, 'cashier2' => DefaultRole::Cashier, 'accountant' => DefaultRole::Accountant, 'monitor' => DefaultRole::Monitor, 'baker' => DefaultRole::ProductionManager] as $username => $role) {
            $user = User::query()->where('username', $username)->sole();
            $this->assertTrue($user->hasRole($role), $username);
            $this->assertTrue(Hash::check(DemoSeeder::PASSWORD, $user->password), $username);
            $this->assertFalse($user->must_change_password);
        }

        // A busy week, every shift closed and counted.
        $this->assertGreaterThan(200, Invoice::query()->where('type', InvoiceType::Direct)->count());
        $this->assertSame(0, Shift::query()->whereNull('closed_at')->count());
        $this->assertSame(DemoSeeder::DAYS * 2, Shift::count());

        // Counted every night after the opening count, each a little off at most.
        $counts = ProductCount::query()->orderBy('id')->get();
        $this->assertCount(DemoSeeder::DAYS + 1, $counts);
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

        $this->assertSame(1, Payment::query()->whereNotNull('order_id')->count());   // the kitchen's payment ahead
        $this->assertTimeOnlyMovesForward(Carbon::parse('2026-11-21 22:30', 'Asia/Gaza'));

        // Work ahead: tomorrow's and the day after's orders, one already being prepared.
        $this->assertSame(6, Order::query()->whereIn('status', OrderStatus::open())->count());
        $this->assertSame(1, Order::query()->where('status', OrderStatus::Preparing)->count());

        $shelter = Customer::query()->where('name', 'مركز إيواء الأمل')->sole();
        $school = Customer::query()->where('name', 'مدرسة الشهداء')->sole();
        $this->assertGreaterThan(0, app(OrderService::class)->institutionDebt($shelter)['overdue_invoices']);
        $this->assertSame(1, bccomp(app(PaymentService::class)->credit($school)['free'], '0', 2));

        // The sponsor's initiative: baked three nights, given out, sold, a little stale; its report adds up.
        $initiative = Initiative::query()->sole();
        $report = app(InitiativeReportService::class)->report($initiative, null, WorkDay::today());
        $this->assertSame(['received' => '300.000', 'baked' => '180.000', 'given' => '135.000', 'sold' => '21.000', 'spoiled' => '2.000'], Arr::except($report['moved'], 'used'));
        $this->assertSame(['flour' => app(InitiativeBalanceService::class)->flourOf($initiative), 'bread' => '22.000'], $report['left']);
        $this->assertSame('52.50', $report['revenue']);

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

    private function assertTimeOnlyMovesForward(Carbon $now): void
    {
        $this->assertSame(0, Invoice::query()->whereColumn('cancelled_at', '<', 'issued_at')->count());

        foreach ([
            'invoices' => Invoice::query()->orderBy('number')->pluck('issued_at'),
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
