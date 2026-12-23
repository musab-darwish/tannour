<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Reports\Debts;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\DebtReportService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The debts report: institutions' debts aged from each invoice's due date,
 * credit and waiting transfers beside the debt (never taken off it), and
 * suppliers' dues aged from their oldest unpaid purchase.
 */
class DebtReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
    }

    /** An institution's invoice of $total, $paid of it paid, due on $due. */
    private function invoice(Customer $institution, string $total, string $due, string $paid = '0.00'): Invoice
    {
        return Invoice::factory()->forInstitution($institution)->create([
            'subtotal' => $total,
            'total' => $total,
            'paid' => $paid,
            'status' => bccomp($paid, '0', 2) > 0 ? InvoiceStatus::PartiallyPaid : InvoiceStatus::Unpaid,
            'due_date' => $due,
        ]);
    }

    private function report(?string $from = null, ?string $to = null): array
    {
        return app(DebtReportService::class)->report($this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_an_institution_debt_is_aged_from_each_due_date(): void
    {
        $school = Customer::factory()->institution()->create(['name' => 'مدرسة النور']);
        $this->invoice($school, '100.00', '2026-11-18');                  // due today: not late yet
        $this->invoice($school, '200.00', '2026-11-17', paid: '50.00');   // 1 day late, 150 left
        $this->invoice($school, '300.00', '2026-10-19');                  // 30 days late
        $this->invoice($school, '400.00', '2026-10-18');                  // 31 days late
        $this->invoice($school, '500.00', '2026-08-19');                  // 91 days late
        Invoice::factory()->forInstitution($school)->create(['status' => InvoiceStatus::Paid, 'paid' => '12.00', 'due_date' => '2026-01-01']);

        [$row] = $this->report()['institutions'];

        $this->assertSame(
            ['current' => '100.00', 'late_30' => '450.00', 'late_60' => '400.00', 'late_90' => '0.00', 'late_more' => '500.00'],
            $row['buckets'],
        );
        $this->assertSame(['owed' => '1450.00', 'overdue' => '1350.00', 'overdue_invoices' => 4, 'days_late' => 91], collect($row)->only(['owed', 'overdue', 'overdue_invoices', 'days_late'])->all());
        $this->assertSame('1350.00', $this->report()['institution_totals']['overdue']);
    }

    public function test_credit_and_waiting_transfers_sit_beside_the_debt_and_the_latest_payer_comes_first(): void
    {
        $school = Customer::factory()->institution()->create(['name' => 'مدرسة النور']);
        $kitchen = Customer::factory()->institution()->archived()->create(['name' => 'تكية الخير']);
        $paidUp = Customer::factory()->institution()->create(['name' => 'جمعية بلا ديون']);

        $this->invoice($school, '100.00', '2026-11-10');
        $this->invoice($kitchen, '900.00', '2026-11-30');
        // Money paid ahead, not yet taken off anything: credit, not less debt.
        Payment::factory()->create(['customer_id' => $school->id, 'amount' => '40.00', 'shift_id' => null, 'method' => 'transfer', 'reference' => 'A1', 'transfer_method_id' => TransferMethod::factory()]);
        Payment::factory()->transfer(TransferMethod::factory()->create())->create([
            'customer_id' => $kitchen->id, 'amount' => '300.00', 'status' => PaymentStatus::Pending, 'confirmed_at' => null, 'confirmed_by' => null,
        ]);
        $this->invoice($paidUp, '50.00', '2026-11-01', paid: '50.00')->update(['status' => InvoiceStatus::Paid]);

        $rows = $this->report()['institutions'];

        $this->assertSame(['مدرسة النور', 'تكية الخير'], array_map(fn (array $row): string => $row['customer']->name, $rows), 'late first; the archived one still owes; the paid-up one is gone');
        $this->assertSame(['owed' => '100.00', 'credit' => '40.00', 'waiting' => '0.00'], collect($rows[0])->only(['owed', 'credit', 'waiting'])->all());
        $this->assertSame(['owed' => '900.00', 'overdue' => '0.00', 'days_late' => null, 'waiting' => '300.00'], collect($rows[1])->only(['owed', 'overdue', 'waiting', 'days_late'])->all());
    }

    public function test_a_supplier_is_aged_from_its_oldest_unpaid_purchase_with_the_period_bought_and_paid(): void
    {
        $mill = Supplier::factory()->create(['name' => 'مطحنة الشمال']);
        $yeast = Supplier::factory()->create(['name' => 'خميرة الوادي']);

        Purchase::factory()->create(['supplier_id' => $mill->id, 'purchased_on' => '2026-10-29', 'total' => '1000.00', 'paid' => '400.00', 'status' => InvoiceStatus::PartiallyPaid]);
        Purchase::factory()->create(['supplier_id' => $mill->id, 'purchased_on' => '2026-11-16', 'total' => '500.00']);
        Purchase::factory()->create(['supplier_id' => $mill->id, 'purchased_on' => '2026-11-17', 'total' => '80.00', 'paid' => '80.00', 'status' => InvoiceStatus::Paid]);
        Purchase::factory()->create(['supplier_id' => $yeast->id, 'purchased_on' => '2026-11-01', 'total' => '60.00', 'paid' => '60.00', 'status' => InvoiceStatus::Paid]);
        SupplierPayment::create(['supplier_id' => $mill->id, 'amount' => '400.00', 'method' => SupplierPaymentMethod::OtherCash, 'paid_at' => '2026-11-16 09:00', 'recorded_by' => $this->owner->id]);
        SupplierPayment::create(['supplier_id' => $mill->id, 'amount' => '80.00', 'method' => SupplierPaymentMethod::OtherCash, 'paid_at' => '2026-11-10 09:00', 'recorded_by' => $this->owner->id]);

        $report = $this->report('2026-11-16', '2026-11-18');

        [$millRow] = $report['suppliers'];
        $this->assertSame(['owed' => '1100.00', 'days' => 20, 'bought' => '580.00', 'paid' => '400.00'], collect($millRow)->only(['owed', 'days', 'bought', 'paid'])->all());
        $this->assertSame(['owed' => '1100.00', 'bought' => '580.00', 'paid' => '400.00', 'refunded' => '0.00'], $report['supplier_totals']);
        $this->assertCount(1, $report['suppliers'], 'a supplier owed nothing and untouched in the period is left out');
    }

    public function test_the_screen_and_its_print_page_show_the_report(): void
    {
        $school = Customer::factory()->institution()->create(['name' => 'مدرسة النور']);
        $this->invoice($school, '250.00', '2026-11-08');

        Livewire::actingAs($this->owner)->test(Debts::class)
            ->assertSee('ديون المؤسسات')
            ->assertSee('مدرسة النور')
            ->assertSee('فاتورة متأخرة، أقدمها منذ 10 أيام');

        $this->actingAs($this->owner)
            ->get(route('reports.debts.print'))
            ->assertOk()
            ->assertSee('تقرير الديون')
            ->assertSee('250.00 شيكل');
    }

    public function test_only_who_may_see_reports_gets_it(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('reports.debts'))->assertForbidden();
        $this->actingAs($cashier)->get(route('reports.debts.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(DebtReportService::class)->report($cashier, ReportPeriod::fromInput(null, null));
    }
}
