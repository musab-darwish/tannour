<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Shift $shift;

    private TransferMethod $bank;

    private PaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = Shift::factory()->for($this->cashier)->create();
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->payments = app(PaymentService::class);
    }

    public function test_only_whoever_takes_money_records_a_payment(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        Shift::factory()->for($baker)->create();

        $this->expectException(AuthorizationException::class);
        $this->payments->receive($baker, '12.00', PaymentMethod::Cash, [$this->unpaidInvoice()->id => '12.00']);
    }

    private function unpaidInvoice(string $total = '12.00', array $attributes = []): Invoice
    {
        return Invoice::factory()->create([
            'status' => InvoiceStatus::Unpaid,
            'subtotal' => $total,
            'total' => $total,
            'paid' => '0.00',
            ...$attributes,
        ]);
    }

    private function institutionInvoice(string $total, ?Customer $customer = null): Invoice
    {
        return Invoice::factory()->forInstitution($customer)->create(['subtotal' => $total, 'total' => $total]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function assertRefused(string $field, array $arguments, ?string $message = null): void
    {
        try {
            $this->payments->receive(...[
                'receiver' => $this->cashier,
                'amount' => '12.00',
                'method' => PaymentMethod::Cash,
                ...$arguments,
            ]);
            $this->fail("Accepted a payment that breaks [{$field}].");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            if ($message !== null) {
                $this->assertStringContainsString($message, $exception->errors()[$field][0]);
            }
        }
    }

    private function refused(callable $statement): string
    {
        try {
            $statement();
        } catch (QueryException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The database accepted it.');
    }

    // ---- Transfer numbers ----------------------------------------------------------

    public function test_a_transfer_number_is_stored_in_one_form_however_it_is_typed(): void
    {
        $this->assertSame('TX12345', PaymentService::normalizeReference(' tx-123 45 '));
        $this->assertSame('987654', PaymentService::normalizeReference('٩٨٧٦٥٤'));
        $this->assertSame('AB12CD', PaymentService::normalizeReference('ab/12.cd'));
    }

    public function test_the_same_transfer_number_is_refused_in_the_same_method_however_it_is_written(): void
    {
        $first = $this->unpaidInvoice(attributes: ['number' => 41]);
        $this->payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$first->id => '12.00'], $this->bank, 'TX-5001');

        foreach (['TX-5001', 'tx 5001', 'TX5001'] as $sameNumber) {
            $this->assertRefused('reference', [
                'method' => PaymentMethod::Transfer,
                'allocations' => [$this->unpaidInvoice()->id => '12.00'],
                'transferMethod' => $this->bank,
                'reference' => $sameNumber,
            ], 'رقم الحوالة TX5001 استُخدم في بنك فلسطين في الفاتورة 41');
        }

        // The same number in another app is a different transfer.
        $wallet = TransferMethod::factory()->create(['name' => 'جوال باي']);
        $this->payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$this->unpaidInvoice()->id => '12.00'], $wallet, 'TX-5001');

        $this->assertSame(2, Payment::where('reference', 'TX5001')->count());
    }

    public function test_a_transfer_number_stays_taken_after_its_invoice_is_cancelled(): void
    {
        $invoice = $this->unpaidInvoice();
        $this->payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$invoice->id => '12.00'], $this->bank, 'TX7000');

        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->cashier->id, 'cancelled_reason' => 'خطأ']);

        $this->assertRefused('reference', [
            'method' => PaymentMethod::Transfer,
            'allocations' => [$this->unpaidInvoice()->id => '12.00'],
            'transferMethod' => $this->bank,
            'reference' => 'TX7000',
        ]);
    }

    public function test_the_database_refuses_a_repeated_transfer_number_that_bypasses_the_service(): void
    {
        Payment::factory()->transfer($this->bank, 'TX9000')->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Payment::factory()->transfer($this->bank, 'TX9000')->create();
    }

    public function test_a_transfer_needs_an_active_method_and_a_valid_number(): void
    {
        $invoice = $this->unpaidInvoice();
        $transfer = ['method' => PaymentMethod::Transfer, 'allocations' => [$invoice->id => '12.00']];

        $this->assertRefused('transfer_method', [...$transfer, 'reference' => 'TX1000']);
        $this->assertRefused('transfer_method', [...$transfer, 'transferMethod' => TransferMethod::factory()->create(['is_active' => false]), 'reference' => 'TX1000']);

        foreach ([null, '', '12', 'رقم١٢٣٤', str_repeat('9', 41)] as $reference) {
            $this->assertRefused('reference', [...$transfer, 'transferMethod' => $this->bank, 'reference' => $reference]);
        }

        $this->assertRefused('method', ['allocations' => [$invoice->id => '12.00'], 'reference' => 'TX1000']);
        $this->assertSame(0, Payment::count());
    }

    // ---- Cash and the shift ----------------------------------------------------------

    public function test_cash_settles_the_invoice_and_goes_into_the_receivers_shift(): void
    {
        $invoice = $this->unpaidInvoice();

        $payment = $this->payments->receive($this->cashier, '12.00', PaymentMethod::Cash, [$invoice->id => '12.00']);

        $this->assertTrue($payment->shift->is($this->shift));
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertTrue($payment->invoices->first()->is($invoice));
        $this->assertSame('12.00', $invoice->fresh()->paid);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_cash_is_refused_without_an_open_shift_or_with_one_left_from_another_day(): void
    {
        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);

        try {
            $this->payments->receive($other, '12.00', PaymentMethod::Cash, [$this->unpaidInvoice()->id => '12.00']);
            $this->fail('Cash was taken without a shift.');
        } catch (ValidationException $exception) {
            $this->assertSame('لا يُستلم نقد بلا وردية مفتوحة. افتح وردية أولاً.', $exception->errors()['method'][0]);
        }

        $this->shift->getConnection()->table('shifts')->where('id', $this->shift->id)->update(['opened_at' => now()->subDay()]);

        $this->assertRefused('method', ['allocations' => [$this->unpaidInvoice()->id => '12.00']], 'منذ يوم سابق');
        $this->assertSame(0, Payment::count());
    }

    public function test_a_transfer_needs_no_shift_but_is_linked_to_one_when_open(): void
    {
        $noShift = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $withoutShift = $this->payments->receive($noShift, '12.00', PaymentMethod::Transfer, [$this->unpaidInvoice()->id => '12.00'], $this->bank, 'TX1001');
        $withShift = $this->payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$this->unpaidInvoice()->id => '12.00'], $this->bank, 'TX1002');

        $this->assertNull($withoutShift->shift_id);
        $this->assertTrue($withShift->shift->is($this->shift));
        $this->assertSame('تحويل — بنك فلسطين', $withShift->methodLabel());
    }

    public function test_cash_is_always_confirmed(): void
    {
        $this->assertRefused('method', ['allocations' => [$this->unpaidInvoice()->id => '12.00'], 'confirmed' => false]);
    }

    // ---- Spreading a payment over invoices --------------------------------------------

    public function test_one_payment_can_settle_several_invoices_and_an_invoice_several_payments(): void
    {
        $customer = Customer::factory()->institution()->create();
        $january = $this->institutionInvoice('100.00', $customer);
        $february = $this->institutionInvoice('80.00', $customer);

        $this->payments->receive($this->cashier, '130.00', PaymentMethod::Cash, [$january->id => '100.00', $february->id => '30.00'], customer: $customer);

        $this->assertSame(InvoiceStatus::Paid, $january->fresh()->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $february->fresh()->status);
        $this->assertSame('50.00', $february->fresh()->balance());

        $this->payments->receive($this->cashier, '50.00', PaymentMethod::Cash, [$february->id => '50.00'], customer: $customer);

        $this->assertSame(InvoiceStatus::Paid, $february->fresh()->status);
        $this->assertSame(2, $february->payments()->count());
    }

    public function test_the_whole_amount_must_be_spread_and_no_invoice_paid_beyond_what_it_owes(): void
    {
        $invoice = $this->institutionInvoice('100.00');

        $this->assertRefused('allocations', ['amount' => '50.00', 'allocations' => [$invoice->id => '40.00']], 'لا يساوي مبلغ الدفعة');
        $this->assertRefused('allocations', ['amount' => '50.00', 'allocations' => []]);
        $this->assertRefused('allocations', ['amount' => '120.00', 'allocations' => [$invoice->id => '120.00']], 'عليها 100.00 ₪ فقط');
        $this->assertRefused('allocations', ['amount' => '10.00', 'allocations' => [999999 => '10.00']], 'غير موجودة');

        foreach (['0', '-5', '1.555', 'abc', '1000000'] as $amount) {
            $this->assertRefused('amount', ['amount' => $amount, 'allocations' => [$invoice->id => $amount]]);
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_a_cancelled_invoice_takes_no_payment(): void
    {
        $invoice = $this->unpaidInvoice();
        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->cashier->id, 'cancelled_reason' => 'خطأ']);

        $this->assertRefused('allocations', ['allocations' => [$invoice->id => '12.00']], 'ملغاة');
    }

    // ---- Pending transfers ----------------------------------------------------------------

    public function test_a_pending_transfer_settles_nothing_until_confirmed(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $invoice = $this->institutionInvoice('100.00');
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $payment = $this->payments->receive($this->cashier, '100.00', PaymentMethod::Transfer, [$invoice->id => '100.00'], $this->bank, 'TX3000', confirmed: false);

        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->fresh()->status);

        // The same debt cannot be claimed by a second transfer meanwhile.
        $this->assertRefused('allocations', ['amount' => '100.00', 'allocations' => [$invoice->id => '100.00']], 'عليها 0.00 ₪ فقط');

        $this->payments->confirm($payment, $accountant);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertTrue($payment->fresh()->confirmed_at !== null);
        $this->assertSame($accountant->id, $payment->fresh()->confirmed_by);

        $this->expectException(ValidationException::class);
        $this->payments->confirm($payment, $accountant);
    }

    // ---- What the database refuses ------------------------------------------------------------

    public function test_the_database_keeps_cash_and_transfers_consistent(): void
    {
        $cases = [
            'payments_method_check' => fn () => Payment::factory()->create(['reference' => 'TX1']),
            'payments_amount_check' => fn () => Payment::factory()->create(['amount' => '0.00']),
            'payments_confirmation_check' => fn () => Payment::factory()->create(['confirmed_at' => null]),
        ];

        foreach ($cases as $constraint => $insert) {
            $this->assertStringContainsString($constraint, $this->refused($insert));
        }

        // A transfer without its number.
        $this->assertStringContainsString('payments_method_check', $this->refused(
            fn () => Payment::factory()->transfer($this->bank)->create(['reference' => null])
        ));

        // Cash outside any shift.
        $this->assertStringContainsString('payments_method_check', $this->refused(
            fn () => Payment::factory()->create(['shift_id' => null])
        ));
    }

    public function test_the_database_refuses_rewriting_or_deleting_payments_and_allocations(): void
    {
        $invoice = $this->unpaidInvoice();
        $payment = $this->payments->receive($this->cashier, '12.00', PaymentMethod::Cash, [$invoice->id => '12.00']);

        $this->assertStringContainsString('only confirming', $this->refused(fn () => DB::table('payments')->update(['amount' => '1.00'])));
        $this->assertStringContainsString('never deleted', $this->refused(fn () => DB::table('payments')->delete()));
        $this->assertStringContainsString('cannot change', $this->refused(fn () => DB::table('payment_allocations')->update(['amount' => '1.00'])));
        $this->assertStringContainsString('cannot be deleted', $this->refused(fn () => DB::table('payment_allocations')->delete()));

        // Spreading more than the payment over invoices.
        $this->assertStringContainsString('more than the payment amount', $this->refused(
            fn () => DB::table('payment_allocations')->insert(['payment_id' => $payment->id, 'invoice_id' => $this->unpaidInvoice()->id, 'amount' => '0.01'])
        ));
    }

    public function test_the_model_refuses_rewriting_a_payment_or_its_allocations(): void
    {
        $payment = $this->payments->receive($this->cashier, '12.00', PaymentMethod::Cash, [$this->unpaidInvoice()->id => '12.00']);
        $allocation = $payment->allocations()->firstOrFail();

        foreach ([
            fn () => $payment->update(['amount' => '1.00']),
            fn () => $payment->delete(),
            fn () => $allocation->update(['amount' => '1.00']),
            fn () => $allocation->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A payment was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('12.00', $payment->fresh()->amount);
    }

    // ---- Activity log ---------------------------------------------------------------------------

    public function test_a_payment_is_logged_in_readable_form(): void
    {
        $invoice = $this->unpaidInvoice(attributes: ['number' => 77]);
        $payment = $this->payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$invoice->id => '12.00'], $this->bank, 'tx-8000');

        $activity = Activity::where('description', ActivityDescription::PaymentReceived->value)->firstOrFail();
        $entry = new ActivityEntry($activity);
        $rows = collect($entry->changes())->keyBy('label');

        $this->assertSame('sales', $activity->log_name);
        $this->assertSame("دفعة #{$payment->id}", $entry->subjectName());
        $this->assertSame('12.00 ₪', $rows['المبلغ']['new']);
        $this->assertSame('تحويل', $rows['طريقة الدفع']['new']);
        $this->assertSame('بنك فلسطين', $rows['تطبيق التحويل']['new']);
        $this->assertSame('TX8000', $rows['رقم الحوالة']['new']);
        $this->assertSame('77', $rows['الفواتير']['new']);
    }
}
