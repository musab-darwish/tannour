<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An institution's credit taken off what it owes, by itself: a payment
 * ahead for an order on that order's invoice, plain credit on the oldest.
 */
class CreditApplicationTest extends TestCase
{
    use RefreshDatabase;

    private OrderService $orders;

    private PaymentService $payments;

    private User $cashier;

    private User $accountant;

    private Customer $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->orders = app(OrderService::class);
        $this->payments = app(PaymentService::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        Shift::factory()->for($this->cashier)->create();
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
    }

    /** 100 kg at 11.00: 1100.00 once delivered whole. */
    private function order(): Order
    {
        return $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-18 12:00', '100', '11', '', (string) Str::uuid());
    }

    private function deliver(Order $order, string $weight = '100'): Invoice
    {
        $this->travel(1)->minutes();   // invoices issued one after another

        return $this->orders->deliver($this->cashier, $order, $weight, (string) Str::uuid());
    }

    private function ahead(Order $order, string $amount): void
    {
        $this->payments->receive($this->cashier, $amount, PaymentMethod::Cash, [], customer: $this->school, order: $order);
    }

    public function test_a_payment_ahead_is_taken_off_its_orders_invoice_on_delivery(): void
    {
        $order = $this->order();
        $this->ahead($order, '500.00');

        $invoice = $this->deliver($order);

        $this->assertSame(['500.00', InvoiceStatus::PartiallyPaid], [$invoice->paid, $invoice->status]);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::CreditApplied->value)->sole());
        $this->assertSame('سامي', $entry->actorName());
        $this->assertContains('500.00 ₪', array_column($entry->changes(), 'new'));
    }

    public function test_paying_ahead_more_than_the_invoice_leaves_the_rest_as_credit(): void
    {
        $order = $this->order();
        $this->ahead($order, '1500.00');

        $invoice = $this->deliver($order);

        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame('400.00', $this->payments->credit($this->school)['available']);
    }

    public function test_a_payment_ahead_waits_for_its_order_and_pays_the_oldest_debt_once_it_is_cancelled(): void
    {
        $older = $this->deliver($this->order());   // 1100.00 owed already
        $later = $this->order();
        $this->ahead($later, '300.00');

        // Another delivery meanwhile: the 300 stays kept for its own order.
        $other = $this->deliver($this->order(), '50');
        $this->assertSame(['0.00', '0.00'], [$older->fresh()->paid, $other->fresh()->paid]);

        // The order is cancelled: the 300 is plain credit, taken off the oldest invoice at once,
        // not left beside a debt until the next invoice.
        $this->orders->cancel($this->cashier, $later, 'ألغت المدرسة الطلب');

        $this->assertSame(['300.00', '0.00'], [$older->fresh()->paid, $other->fresh()->paid]);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
        $this->assertSame('1350.00', $this->orders->institutionDebt($this->school)['owed']);
    }

    public function test_an_invoices_money_given_back_as_credit_pays_the_oldest_debt_at_once(): void
    {
        $order = $this->order();
        $this->ahead($order, '500.00');
        $wrong = $this->deliver($order);   // 1100.00, 500 of it paid ahead
        $this->payments->receive($this->cashier, '600.00', PaymentMethod::Cash, [$wrong->id => '600.00'], customer: $this->school);
        $owed = $this->deliver($this->order(), '20');   // 220.00, not paid
        $this->assertSame(InvoiceStatus::Paid, $wrong->fresh()->status);

        // Whoever may only cancel invoices still sends the credit where it belongs.
        $auditor = User::factory()->create()->givePermissionTo(Permission::CancelInvoices->value);
        app(CancellationService::class)->cancel($wrong->fresh(), $auditor, 'كُتب الوزن خطأ');

        // The 500 is kept for its order, open again; the other 600 paid the 220 at once.
        $this->assertSame([InvoiceStatus::Paid, '220.00'], [$owed->fresh()->status, $owed->fresh()->paid]);
        $credit = $this->payments->credit($this->school);
        $this->assertSame(['880.00', '500.00', '380.00'], [$credit['available'], $credit['reserved'], $credit['free']]);
        $this->assertSame('500.00', $this->payments->reservedFor($order->fresh()));
    }

    public function test_a_confirmed_transfer_beyond_its_invoice_pays_the_oldest_debt(): void
    {
        $bank = TransferMethod::factory()->create();
        $january = $this->deliver($this->order(), '20');    // 220.00
        $february = $this->deliver($this->order(), '30');   // 330.00

        // 330 for February, sent with 200 more; nobody has checked it yet.
        $transfer = $this->payments->receive($this->cashier, '530.00', PaymentMethod::Transfer, [$february->id => '330.00'], $bank, 'TX9000', $this->school, confirmed: false);
        $this->assertSame(['0.00', '0.00'], [$january->fresh()->paid, $february->fresh()->paid]);
        $this->assertSame('200.00', $this->payments->credit($this->school)['pending']);

        $this->payments->confirm($transfer, $this->accountant);

        $this->assertSame([InvoiceStatus::PartiallyPaid, '200.00'], [$january->fresh()->status, $january->fresh()->paid]);
        $this->assertSame(InvoiceStatus::Paid, $february->fresh()->status);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
    }

    public function test_a_rejected_transfer_is_never_taken_off_anything(): void
    {
        $bank = TransferMethod::factory()->create();
        $never = $this->payments->receive($this->cashier, '400.00', PaymentMethod::Transfer, [], $bank, 'TX9100', $this->school, confirmed: false);
        $this->payments->reject($never, $this->accountant, 'لا يوجد تحويل بهذا الرقم');

        $invoice = $this->deliver($this->order());

        $this->assertSame(['0.00', InvoiceStatus::Unpaid], [$invoice->paid, $invoice->status]);
        $this->assertSame(0, Activity::query()->where('description', ActivityDescription::CreditApplied->value)->count());
    }

    public function test_a_rejected_transfer_leaves_its_invoice_to_the_credit_held_back_from_it(): void
    {
        $bank = TransferMethod::factory()->create();
        $invoice = $this->deliver($this->order(), '20');   // 220.00

        // The school says it sent a transfer; it is held for the invoice until checked.
        $transfer = app(InstitutionPaymentService::class)->receive($this->cashier, $this->school, '220.00', PaymentMethod::Transfer, $bank, 'TX9200', null, (string) Str::uuid());
        // It pays in cash as well: the invoice is held by the transfer, so the cash is credit.
        app(InstitutionPaymentService::class)->receive($this->cashier, $this->school, '220.00', PaymentMethod::Cash, null, null, null, (string) Str::uuid());
        $this->assertSame(['0.00', '220.00'], [$invoice->fresh()->paid, $this->payments->credit($this->school)['free']]);

        // The transfer never arrived: the invoice is owed again, and the cash pays it at once.
        $this->payments->reject($transfer, $this->accountant, 'لا يوجد تحويل بهذا الرقم');

        $this->assertSame([InvoiceStatus::Paid, '220.00'], [$invoice->fresh()->status, $invoice->fresh()->paid]);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
    }

    public function test_only_whoever_handles_institution_invoices_or_transfers_applies_credit(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        $this->expectException(AuthorizationException::class);
        $this->payments->applyCredit($this->school, $baker);
    }
}
