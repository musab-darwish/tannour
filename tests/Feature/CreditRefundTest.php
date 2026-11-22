<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Livewire\Institutions\CreditRefund as RefundSection;
use App\Livewire\Institutions\Payment as PaymentPage;
use App\Models\Activity;
use App\Models\CreditRefund;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * Giving an institution its credit back: only the free part, from a
 * drawer or by transfer, with a reason, and never spent again.
 */
class CreditRefundTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $payments;

    private User $owner;

    private User $cashier;

    private Shift $drawer;

    private Customer $shelter;

    private TransferMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->payments = app(PaymentService::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->drawer = Shift::factory()->for($this->cashier)->create();
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل']);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
    }

    /** Money the shelter paid with nothing to pay yet: all credit. */
    private function credit(string $amount): Payment
    {
        return $this->payments->receive($this->cashier, $amount, PaymentMethod::Cash, [], customer: $this->shelter);
    }

    private function refund(string $amount, PaymentMethod $method = PaymentMethod::Cash, ?User $by = null, ?string $token = null, ?string $reference = null, string $reason = 'أُغلق المركز وتوقف عن الطلب'): Payment
    {
        return $this->payments->refundCredit(
            $by ?? $this->owner,
            $this->shelter,
            $amount,
            $method,
            $method === PaymentMethod::Cash ? $this->drawer : null,
            $method === PaymentMethod::Transfer ? $this->bank : null,
            $reference,
            $reason,
            $token ?? (string) Str::uuid(),
        );
    }

    public function test_free_credit_is_given_back_from_a_drawer_and_never_spent_again(): void
    {
        $this->credit('200.00');
        $this->credit('300.00');
        $expectedBefore = app(ShiftService::class)->expectedCash($this->drawer);

        $refund = $this->refund('٣٤٠');

        $this->assertSame([PaymentKind::Refund, '340.00', 'أُغلق المركز وتوقف عن الطلب'], [$refund->kind, $refund->amount, $refund->note]);
        $this->assertTrue($refund->customer->is($this->shelter));
        $this->assertSame(bcsub($expectedBefore, '340.00', 2), app(ShiftService::class)->expectedCash($this->drawer));
        $this->assertSame('160.00', $this->payments->credit($this->shelter)['free']);

        // Taken from the oldest payment first.
        $this->assertSame(['200.00', '140.00'], CreditRefund::query()->orderBy('id')->pluck('amount')->all());

        // The next invoice gets only what is left: 160, not 500.
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->shelter, Product::query()->sole(), '2026-11-18 12:00', '50', '11', '', (string) Str::uuid());
        $invoice = $orders->deliver($this->cashier, $order, '50', (string) Str::uuid());

        $this->assertSame([InvoiceStatus::PartiallyPaid, '160.00'], [$invoice->status, $invoice->paid]);

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::CreditRefunded->value)->sole());
        $this->assertSame('أبو خالد', $entry->actorName());
        $this->assertContains('أُغلق المركز وتوقف عن الطلب', array_column($entry->changes(), 'new'));
    }

    public function test_money_paid_ahead_for_an_open_order_is_not_refunded_until_the_order_is_cancelled(): void
    {
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->shelter, Product::query()->sole(), '2026-11-19 07:00', '50', '11', '', (string) Str::uuid());
        $orders->receiveAdvance($this->cashier, $order, '300', PaymentMethod::Cash, null, null, (string) Str::uuid());

        $this->assertSame(['available' => '300.00', 'reserved' => '300.00', 'free' => '0.00', 'pending' => '0.00'], $this->payments->credit($this->shelter));
        $this->assertThrows(fn () => $this->refund('300'), ValidationException::class);

        $orders->cancel($this->cashier, $order, 'أُغلق المركز');
        $this->refund('300');

        $this->assertSame('0.00', $this->payments->credit($this->shelter)['available']);
    }

    public function test_no_more_than_the_free_credit_and_never_without_a_reason(): void
    {
        $this->credit('100.00');

        try {
            $this->refund('150');
            $this->fail('More than the credit was refunded.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('100.00', $exception->errors()['amount'][0]);
        }

        $this->assertThrows(fn () => $this->refund('50', reason: ' لا '), ValidationException::class);
        $this->assertSame(0, Payment::query()->where('kind', PaymentKind::Refund)->count());
    }

    public function test_cash_is_never_refunded_beyond_what_the_drawer_holds(): void
    {
        // 900 credit that came by transfer: the drawer holds only its opening 200.
        $this->payments->receive($this->cashier, '900.00', PaymentMethod::Transfer, [], $this->bank, 'TX9000', $this->shelter);

        try {
            $this->refund('500');
            $this->fail('More cash was refunded than the drawer holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('200.00', $exception->errors()['refund_shift'][0]);
        }

        // By transfer it can be given back, and from the drawer within what it holds.
        $this->refund('500', PaymentMethod::Transfer, reference: 'RF5000');
        $this->refund('200');

        $this->assertSame('0.00', app(ShiftService::class)->expectedCash($this->drawer));
    }

    public function test_only_whoever_holds_the_permission_refunds_credit(): void
    {
        $this->credit('100.00');

        $this->assertThrows(fn () => $this->refund('50', by: $this->cashier), AuthorizationException::class);

        // Granted to one user directly, as a sensitive permission.
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $accountant->givePermissionTo('credit.refund');
        $this->refund('50', by: $accountant);

        $this->assertSame('50.00', $this->payments->credit($this->shelter)['free']);
    }

    public function test_a_transfer_refund_needs_a_number_never_used_and_a_double_tap_refunds_once(): void
    {
        $this->credit('100.00');
        $token = (string) Str::uuid();

        $this->assertThrows(fn () => $this->refund('40', PaymentMethod::Transfer), ValidationException::class);   // no number

        $refund = $this->refund('40', PaymentMethod::Transfer, token: $token, reference: 'rf-1001');
        $this->assertTrue($refund->is($this->refund('40', PaymentMethod::Transfer, token: $token, reference: 'rf-1001')));
        $this->assertSame([null, 'RF1001'], [$refund->shift_id, $refund->reference]);
        $this->assertSame('60.00', $this->payments->credit($this->shelter)['free']);

        $this->assertThrows(fn () => $this->refund('10', PaymentMethod::Transfer, reference: 'RF1001'), ValidationException::class);
    }

    public function test_the_database_never_lets_refunded_money_out_twice(): void
    {
        $payment = $this->credit('100.00');
        $refund = $this->refund('60');
        $other = Customer::factory()->institution()->create();
        $theirs = $this->payments->receive($this->cashier, '50.00', PaymentMethod::Cash, [], customer: $other);

        $refused = [
            'more than the payment holds' => fn () => DB::table('credit_refunds')->insert(['refund_id' => $refund->id, 'payment_id' => $payment->id, 'amount' => '50.00']),
            "another customer's payment" => fn () => DB::table('credit_refunds')->insert(['refund_id' => $refund->id, 'payment_id' => $theirs->id, 'amount' => '10.00']),
            'a refund rewritten' => fn () => DB::table('credit_refunds')->where('refund_id', $refund->id)->update(['amount' => '1.00']),
            'a refund deleted' => fn () => DB::table('credit_refunds')->where('refund_id', $refund->id)->delete(),
        ];

        foreach ($refused as $what => $attempt) {
            try {
                $attempt();
                $this->fail("The database let through: {$what}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Spreading the refunded money over an invoice is refused too.
        $invoice = Invoice::factory()->forInstitution($this->shelter)->create(['subtotal' => '100.00', 'total' => '100.00']);
        $this->assertThrows(fn () => DB::table('payment_allocations')->insert(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount' => '50.00']), QueryException::class);

        $this->expectException(LogicException::class);
        CreditRefund::query()->firstOrFail()->delete();
    }

    // ---- The screen ----------------------------------------------------------

    public function test_the_refund_section_refunds_after_a_review(): void
    {
        $this->credit('200.00');

        Livewire::actingAs($this->owner)->test(RefundSection::class, ['customer' => $this->shelter])
            ->assertSee('ردّ رصيد')
            ->call('start')
            ->assertSet('amount', '200.00')
            ->assertSet('refundShiftId', (string) $this->drawer->id)
            ->set('amount', '150')
            ->set('reason', 'أُغلق المركز')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee('فينقص النقد المتوقع فيها')
            ->call('refund')
            ->assertDispatched('toast')
            ->assertDispatched('credit-refunded')
            ->assertSet('open', false);

        $this->assertSame('50.00', $this->payments->credit($this->shelter)['free']);
    }

    public function test_the_refund_section_says_what_is_wrong_under_its_field(): void
    {
        $this->credit('100.00');

        Livewire::actingAs($this->owner)->test(RefundSection::class, ['customer' => $this->shelter])
            ->call('start')
            ->set('amount', '500')
            ->set('reason', 'أُغلق المركز')
            ->call('review')
            ->assertHasErrors('amount')
            ->set('amount', '50')
            ->set('reason', '')
            ->call('review')
            ->assertHasErrors('reason')
            ->set('reason', 'أُغلق المركز')
            ->set('refundShiftId', '')
            ->call('review')
            ->assertHasErrors('refundShiftId')
            ->call('refund');   // not reviewed: nothing happens

        $this->assertSame(0, Payment::query()->where('kind', PaymentKind::Refund)->count());
    }

    public function test_the_refund_section_is_only_for_whoever_holds_the_permission(): void
    {
        $this->credit('100.00');

        Livewire::actingAs($this->cashier)->test(PaymentPage::class, ['customer' => $this->shelter])->assertDontSee('ردّ الرصيد الدائن');
        Livewire::actingAs($this->owner)->test(PaymentPage::class, ['customer' => $this->shelter])->assertSee('ردّ الرصيد الدائن');
        Livewire::actingAs($this->cashier)->test(RefundSection::class, ['customer' => $this->shelter])->assertForbidden();
    }
}
