<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Institutions\Statement;
use App\Livewire\Invoices\Show;
use App\Livewire\Orders\Advance;
use App\Livewire\Orders\Editor;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An institution paying ahead for its order, from the order's screen, and
 * what happens to that money when the order or its invoice is cancelled.
 */
class AdvancePaymentTest extends TestCase
{
    use RefreshDatabase;

    private OrderService $orders;

    private PaymentService $payments;

    private User $owner;

    private User $cashier;

    private Customer $school;

    private TransferMethod $bank;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->orders = app(OrderService::class);
        $this->payments = app(PaymentService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        // 100 kg at 11.00: 1100.00 once delivered whole.
        $this->order = $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-18 12:00', '100', '11', '', (string) Str::uuid());
    }

    private function advance(string $amount, PaymentMethod $method = PaymentMethod::Cash, ?User $by = null, ?string $token = null, ?string $reference = null): Payment
    {
        return $this->orders->receiveAdvance(
            $by ?? $this->cashier,
            $this->order,
            $amount,
            $method,
            $method === PaymentMethod::Transfer ? $this->bank : null,
            $reference,
            $token ?? (string) Str::uuid(),
        );
    }

    // ---- The service -------------------------------------------------------

    public function test_cash_paid_ahead_goes_into_the_drawer_and_waits_for_the_order(): void
    {
        $token = (string) Str::uuid();

        $payment = $this->advance('٥٠٠', token: $token);
        $again = $this->advance('500', token: $token);   // a double tap

        $this->assertTrue($payment->is($again));
        $this->assertSame([PaymentStatus::Confirmed, PaymentKind::Payment, '500.00'], [$payment->status, $payment->kind, $payment->amount]);
        $this->assertTrue($payment->order->is($this->order));
        $this->assertTrue($payment->customer->is($this->school));
        $this->assertNotNull($payment->shift_id);
        $this->assertSame('500.00', $this->payments->credit($this->school)['available']);

        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($colleague)->create();
        $this->assertThrows(fn () => $this->advance('500', by: $colleague, token: $token), ValidationException::class);
    }

    public function test_a_transfer_paid_ahead_waits_for_confirmation_unless_its_recorder_may_confirm(): void
    {
        $this->assertSame(PaymentStatus::Pending, $this->advance('300', PaymentMethod::Transfer, reference: 'TX100')->status);
        $this->assertSame(PaymentStatus::Confirmed, $this->advance('200', PaymentMethod::Transfer, $this->owner, reference: 'TX101')->status);
    }

    public function test_only_whoever_records_payments_takes_one_ahead_and_only_for_an_open_order(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->assertThrows(fn () => $this->advance('100', by: $baker), AuthorizationException::class);

        $this->orders->cancel($this->cashier, $this->order, 'ألغت المدرسة الطلب');
        $this->assertThrows(fn () => $this->advance('100'), ValidationException::class);

        $this->assertSame(0, Payment::count());
    }

    // ---- Cancelling ------------------------------------------------------------

    public function test_a_cancelled_order_leaves_its_money_as_credit(): void
    {
        $this->advance('500');

        $this->orders->cancel($this->cashier, $this->order, 'ألغت المدرسة الطلب');
        $next = $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-19 07:00', '20', '11', '', (string) Str::uuid());
        $invoice = $this->orders->deliver($this->cashier, $next, '20', (string) Str::uuid());

        $this->assertSame([InvoiceStatus::Paid, '220.00'], [$invoice->status, $invoice->paid]);
        $this->assertSame('280.00', $this->payments->credit($this->school)['available']);
    }

    public function test_cancelling_an_invoice_paid_ahead_gives_the_money_back_as_credit_for_the_right_weight(): void
    {
        $this->advance('500');
        $wrong = $this->orders->deliver($this->cashier, $this->order, '470', (string) Str::uuid());   // 5170.00, 500 of it paid
        $this->assertSame('500.00', $wrong->paid);

        app(CancellationService::class)->cancel($wrong, $this->owner, 'كُتب الوزن 470 بدل 47');

        // Nothing left the drawer: the 500 is the school's again, kept for its order.
        $this->assertSame(0, Payment::query()->where('kind', PaymentKind::Refund)->count());
        $this->assertSame('500.00', $this->payments->credit($this->school)['available']);
        $this->assertSame(OrderStatus::Ready, $this->order->fresh()->status);

        $right = $this->orders->deliver($this->cashier, $this->order->fresh(), '47', (string) Str::uuid());   // 517.00

        $this->assertSame([InvoiceStatus::PartiallyPaid, '500.00'], [$right->status, $right->paid]);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
    }

    public function test_money_refunded_on_cancelling_does_not_come_back_as_credit(): void
    {
        $this->advance('500');
        $invoice = $this->orders->deliver($this->cashier, $this->order, '100', (string) Str::uuid());

        app(CancellationService::class)->cancel($invoice, $this->owner, 'ألغت المدرسة الطلب كله', PaymentMethod::Cash, Shift::query()->firstOrFail());

        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
    }

    public function test_anyone_elses_paid_invoice_still_needs_its_refund(): void
    {
        $sale = Invoice::factory()->create(['status' => InvoiceStatus::Unpaid, 'subtotal' => '12.00', 'total' => '12.00', 'paid' => '0.00']);
        $this->payments->receive($this->cashier, '12.00', PaymentMethod::Cash, [$sale->id => '12.00']);

        try {
            app(CancellationService::class)->cancel($sale->fresh(), $this->owner, 'بيع بالخطأ');
            $this->fail('A paid sale was cancelled without its refund.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund_method', $exception->errors());
        }
    }

    // ---- The screens ---------------------------------------------------------

    public function test_a_payment_ahead_is_taken_from_the_orders_screen_after_a_review(): void
    {
        $page = Livewire::actingAs($this->cashier)->test(Advance::class, ['order' => $this->order])
            ->assertSee('دفعة مقدمة')
            ->set('amount', '٥٠٠')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSet('reviewing', true)
            ->assertSee('نقداً في درجك');

        $this->assertSame(0, Payment::count());

        $page->call('record')
            ->assertDispatched('toast')
            ->assertDispatched('advance-recorded')
            ->assertSet('reviewing', false)
            ->assertSet('amount', '')
            ->assertSee('500.00');

        $this->assertSame('500.00', Payment::query()->sole()->amount);
    }

    public function test_the_payment_form_says_what_is_wrong_under_its_field(): void
    {
        $this->advance('100', PaymentMethod::Transfer, $this->owner, reference: 'TX700');

        Livewire::actingAs($this->cashier)->test(Advance::class, ['order' => $this->order])
            ->set('amount', '0')
            ->call('review')
            ->assertHasErrors('amount')
            ->set('amount', '50')
            ->set('method', 'transfer')
            ->call('review')
            ->assertHasErrors('transferMethodId')
            ->set('transferMethodId', (string) $this->bank->id)
            ->set('reference', 'tx-700')
            ->call('review')
            ->assertHasErrors('reference')
            ->assertSet('reviewing', false)
            ->call('record');   // not reviewed: nothing happens

        $this->assertSame(1, Payment::count());
    }

    public function test_what_the_payment_form_holds_for_the_server_stays_there(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->cashier)->test(Advance::class, ['order' => $this->order])->set('orderId', 999);
    }

    public function test_the_order_shows_the_institutions_credit_and_what_cancelling_does_with_it(): void
    {
        $this->advance('500');

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $this->order])
            ->assertSee('لها رصيد دائن')
            ->assertSee('المدفوع مقدماً (500.00 ₪) يبقى رصيداً لـمدرسة الشهداء، يُخصم من فاتورتها القادمة.');
    }

    public function test_cancelling_says_the_money_paid_ahead_pays_what_is_owed_first(): void
    {
        $earlier = $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-18 10:00', '20', '11', '', (string) Str::uuid());
        $this->orders->deliver($this->cashier, $earlier, '20', (string) Str::uuid());   // 220.00 owed
        $this->advance('500');

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $this->order])
            ->assertSee('المدفوع مقدماً (500.00 ₪) يبقى رصيداً لـمدرسة الشهداء، يُخصم في الحال مما عليها، وما زاد من فاتورتها القادمة.');
    }

    public function test_the_order_says_its_own_advance_is_kept_for_it(): void
    {
        $this->advance('500');
        $this->advance('80', PaymentMethod::Transfer, reference: 'TX300');   // pending: not credit yet

        $this->assertSame('500.00', $this->payments->reservedFor($this->order));
        $this->assertSame(['500.00', '500.00', '0.00'], array_values(array_intersect_key($this->payments->credit($this->school), array_flip(['available', 'reserved', 'free']))));

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $this->order])
            ->assertSeeText(['لها رصيد دائن', 'كله مدفوع مقدماً لهذا الطلب', 'و'.Money::display('80.00').' بانتظار التأكيد']);

        // Taking another order: the same money is kept for an order that is not this one.
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->school->id)
            ->assertSeeText(['لها رصيد دائن', 'كله محجوز لطلبات لم تُسلَّم'])
            ->assertDontSee('لهذا الطلب');

        // Its order cancelled, the money is anyone's: nothing to split.
        $this->orders->cancel($this->cashier, $this->order, 'ألغت المدرسة الطلب');

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->school->id)
            ->assertSee('لها رصيد دائن')
            ->assertDontSee('محجوز لطلبات')
            ->assertDontSee('كله');
    }

    public function test_the_credit_on_an_order_splits_into_its_own_advance_other_orders_and_the_rest(): void
    {
        $this->advance('500');
        $other = $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-19 07:00', '20', '11', '', (string) Str::uuid());
        $this->orders->receiveAdvance($this->cashier, $other, '200', PaymentMethod::Cash, null, null, (string) Str::uuid());
        $dropped = $this->orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-20 07:00', '10', '11', '', (string) Str::uuid());
        $this->orders->receiveAdvance($this->cashier, $dropped, '100', PaymentMethod::Cash, null, null, (string) Str::uuid());
        $this->orders->cancel($this->cashier, $dropped, 'ألغت المدرسة الطلب');

        $credit = $this->payments->credit($this->school);
        $this->assertSame(['800.00', '700.00', '100.00'], [$credit['available'], $credit['reserved'], $credit['free']]);
        $this->assertSame(['500.00', '200.00', '0.00'], [$this->payments->reservedFor($this->order), $this->payments->reservedFor($other), $this->payments->reservedFor($dropped)]);

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $this->order])
            ->assertSeeText([
                'منها '.Money::display('500.00').' مدفوع مقدماً لهذا الطلب',
                'ومنها '.Money::display('200.00').' محجوز لطلبات أخرى لم تُسلَّم',
                'والباقي '.Money::display('100.00').' يُخصم من فاتورتها القادمة',
            ]);

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->school->id)
            ->assertSeeText(['منها '.Money::display('700.00').' محجوز لطلبات لم تُسلَّم', 'والباقي '.Money::display('100.00').' يُخصم من فاتورتها القادمة'])
            ->assertDontSee('لهذا الطلب');

        // Its statement words it as the payment page does.
        $this->actingAs($this->cashier);
        Livewire::test(Statement::class, ['customer' => $this->school])
            ->assertSeeText('منها '.Money::display('700.00').' محجوز لطلبات لم تُسلَّم');
    }

    public function test_the_invoice_cancel_form_offers_credit_first_for_an_institution(): void
    {
        $this->advance('500');
        $invoice = $this->orders->deliver($this->cashier, $this->order, '100', (string) Str::uuid());

        Livewire::actingAs($this->owner)->test(Show::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->assertSet('refundMethod', Show::TO_CREDIT)
            ->assertSee('رصيداً للمؤسسة')
            ->set('reason', 'كُتب الوزن خطأ')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee('رصيداً لـمدرسة الشهداء، يُخصم مما عليها أو من فاتورتها القادمة.')
            ->call('cancel')
            ->assertDispatched('toast');

        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->assertSame('500.00', $this->payments->credit($this->school)['available']);

        // A direct sale is not offered credit.
        $sale = Invoice::factory()->create(['status' => InvoiceStatus::Unpaid, 'subtotal' => '12.00', 'total' => '12.00', 'paid' => '0.00']);
        $this->payments->receive($this->cashier, '12.00', PaymentMethod::Cash, [$sale->id => '12.00']);

        Livewire::actingAs($this->owner)->test(Show::class, ['invoice' => $sale])
            ->call('startCancelling')
            ->assertDontSee('رصيداً للمؤسسة')
            ->set('refundMethod', Show::TO_CREDIT)
            ->set('reason', 'بيع بالخطأ')
            ->call('review')
            ->assertHasErrors('refundMethod');
    }
}
