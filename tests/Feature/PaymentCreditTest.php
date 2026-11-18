<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * An institution paying more than its invoices take, or ahead of them:
 * what is not spread over invoices stays its credit.
 */
class PaymentCreditTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $payments;

    private User $cashier;

    private TransferMethod $bank;

    private Customer $shelter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->payments = app(PaymentService::class);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل']);
    }

    private function invoice(string $total, ?Customer $customer = null): Invoice
    {
        return Invoice::factory()->forInstitution($customer ?? $this->shelter)->create(['subtotal' => $total, 'total' => $total]);
    }

    /**
     * @param  array<int, string>  $allocations
     */
    private function transfer(string $amount, array $allocations, string $reference, bool $confirmed = true, ?Customer $customer = null): Payment
    {
        return $this->payments->receive($this->cashier, $amount, PaymentMethod::Transfer, $allocations, $this->bank, $reference, $customer ?? $this->shelter, confirmed: $confirmed);
    }

    public function test_what_an_institution_pays_beyond_its_invoice_stays_its_credit(): void
    {
        $invoice = $this->invoice('660.00');

        $this->transfer('1000.00', [$invoice->id => '660.00'], 'TX1000');

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(['available' => '340.00', 'reserved' => '0.00', 'free' => '340.00', 'pending' => '0.00'], $this->payments->credit($this->shelter));

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::PaymentReceived->value)->sole());
        $this->assertContains('340.00 ₪', array_column($entry->changes(), 'new'));
    }

    public function test_an_institution_can_pay_ahead_of_any_invoice_and_for_an_order(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->shelter->id]);

        $payment = $this->payments->receive($this->cashier, '200.00', PaymentMethod::Cash, [], customer: $this->shelter, order: $order);

        $this->assertTrue($payment->order->is($order));
        $this->assertSame('200.00', $this->payments->credit($this->shelter)['available']);
        $this->assertSame(0, $payment->allocations()->count());
    }

    public function test_anyone_else_pays_exactly_what_they_spread(): void
    {
        $person = Customer::factory()->create();
        $theirs = Invoice::factory()->create(['customer_id' => $person->id, 'status' => InvoiceStatus::Unpaid, 'subtotal' => '12.00', 'total' => '12.00', 'paid' => '0.00']);

        foreach ([
            fn () => $this->transfer('20.00', [$theirs->id => '12.00'], 'TX2000', customer: $person),   // more than spread
            fn () => $this->transfer('12.00', [], 'TX2001', customer: $person),                          // nothing spread
            fn () => $this->payments->receive($this->cashier, '20.00', PaymentMethod::Cash, [$theirs->id => '12.00']),   // no customer
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A payment left an amount unspread for someone who is not an institution.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('allocations', $exception->errors());
            }
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_an_institution_spreads_no_more_than_it_paid_and_only_on_its_own_invoices(): void
    {
        $invoice = $this->invoice('500.00');
        $another = $this->invoice('100.00', Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']));

        try {
            $this->transfer('100.00', [$invoice->id => '150.00'], 'TX3000');
            $this->fail('More was spread than paid.');
        } catch (ValidationException $exception) {
            $this->assertSame('ما خُصّص للفواتير أكثر من مبلغ الدفعة.', $exception->errors()['allocations'][0]);
        }

        try {
            $this->transfer('100.00', [$another->id => '100.00'], 'TX3001');
            $this->fail("Another institution's invoice was paid.");
        } catch (ValidationException $exception) {
            $this->assertSame('الفاتورة '.$another->number.' ليست لـمركز إيواء الأمل.', $exception->errors()['allocations'][0]);
        }
    }

    public function test_the_order_must_be_the_institutions_own_and_not_cancelled(): void
    {
        $theirs = Order::factory()->create();   // another institution's
        $cancelled = Order::factory()->create(['customer_id' => $this->shelter->id, 'status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->cashier->id, 'cancelled_reason' => 'ألغته المؤسسة']);

        foreach ([$theirs, $cancelled] as $order) {
            $this->assertThrows(
                fn () => $this->payments->receive($this->cashier, '50.00', PaymentMethod::Cash, [], customer: $this->shelter, order: $order),
                ValidationException::class,
            );
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_only_money_known_to_have_arrived_is_credit(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $invoice = $this->invoice('300.00');

        $waiting = $this->transfer('500.00', [$invoice->id => '300.00'], 'TX4000', confirmed: false);
        $this->assertSame(['available' => '0.00', 'reserved' => '0.00', 'free' => '0.00', 'pending' => '200.00'], $this->payments->credit($this->shelter));

        $this->payments->confirm($waiting, $accountant);
        $this->assertSame(['available' => '200.00', 'reserved' => '0.00', 'free' => '200.00', 'pending' => '0.00'], $this->payments->credit($this->shelter));

        $never = $this->transfer('80.00', [], 'TX4001', confirmed: false);
        $this->payments->reject($never, $accountant, 'لا يوجد تحويل بهذا الرقم');
        $this->assertSame(['available' => '200.00', 'reserved' => '0.00', 'free' => '200.00', 'pending' => '0.00'], $this->payments->credit($this->shelter));
    }

    public function test_the_database_keeps_a_payments_order_with_its_customer_and_unchanged(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->shelter->id]);
        $payment = $this->payments->receive($this->cashier, '50.00', PaymentMethod::Cash, [], customer: $this->shelter, order: $order);
        $row = fn () => DB::table('payments')->where('id', $payment->id);

        $this->assertThrows(fn () => $row()->update(['order_id' => Order::factory()->create(['customer_id' => $this->shelter->id])->id]), QueryException::class);

        $pending = $this->transfer('20.00', [], 'TX5000', confirmed: false);
        $this->assertThrows(fn () => DB::table('payments')->where('id', $pending->id)->update(['order_id' => $order->id]), QueryException::class);

        $this->assertThrows(fn () => DB::table('payments')->insert([
            'kind' => 'payment', 'method' => 'cash', 'amount' => '5.00', 'order_id' => $order->id, 'shift_id' => Shift::query()->value('id'),
            'status' => 'confirmed', 'received_at' => now(), 'received_by' => $this->cashier->id, 'confirmed_at' => now(), 'confirmed_by' => $this->cashier->id,
        ]), QueryException::class);   // an order with no customer
    }
}
