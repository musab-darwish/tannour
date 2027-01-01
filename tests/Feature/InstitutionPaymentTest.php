<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Customers\Index as CustomersIndex;
use App\Livewire\Institutions\Payment as PaymentPage;
use App\Livewire\Invoices\Show;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Services\PaymentService;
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
 * An institution paying what it owes in one payment: spread over its
 * invoices (one chosen first, or the oldest), the rest its credit.
 */
class InstitutionPaymentTest extends TestCase
{
    use RefreshDatabase;

    private InstitutionPaymentService $institutionPayments;

    private PaymentService $payments;

    private User $owner;

    private User $cashier;

    private Customer $school;

    private TransferMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->institutionPayments = app(InstitutionPaymentService::class);
        $this->payments = app(PaymentService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
    }

    /** An invoice for the school of $kilos × 11.00, issued after the previous one. */
    private function invoice(string $kilos): Invoice
    {
        $this->travel(1)->minutes();
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-18 12:00', $kilos, '11', '', (string) Str::uuid());

        return $orders->deliver($this->cashier, $order, $kilos, (string) Str::uuid());
    }

    private function pay(string $amount, ?Invoice $first = null, PaymentMethod $method = PaymentMethod::Cash, ?User $by = null, ?string $token = null, ?Customer $institution = null): Payment
    {
        return $this->institutionPayments->receive(
            $by ?? $this->cashier,
            $institution ?? $this->school,
            $amount,
            $method,
            $method === PaymentMethod::Transfer ? $this->bank : null,
            $method === PaymentMethod::Transfer ? 'TX'.random_int(1000, 9999) : null,
            $first?->id,
            $token ?? (string) Str::uuid(),
        );
    }

    // ---- The service ----------------------------------------------------------

    public function test_a_payment_goes_to_the_oldest_invoices_first(): void
    {
        [$first, $second, $third] = [$this->invoice('20'), $this->invoice('30'), $this->invoice('40')];   // 220, 330, 440

        $this->pay('٦٠٠');

        $this->assertSame([InvoiceStatus::Paid, InvoiceStatus::Paid, InvoiceStatus::PartiallyPaid], [$first->fresh()->status, $second->fresh()->status, $third->fresh()->status]);
        $this->assertSame('50.00', $third->fresh()->paid);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
        $this->assertSame(1, Activity::query()->where('description', ActivityDescription::PaymentReceived->value)->count());
    }

    public function test_a_chosen_invoice_is_paid_first_and_the_rest_goes_to_the_oldest(): void
    {
        [$first, $second, $third] = [$this->invoice('20'), $this->invoice('30'), $this->invoice('40')];

        $this->pay('500', $third);

        $this->assertSame(['60.00', '0.00', '440.00'], [$first->fresh()->paid, $second->fresh()->paid, $third->fresh()->paid]);
    }

    public function test_what_is_paid_beyond_the_debt_is_credit(): void
    {
        $invoice = $this->invoice('20');

        $this->pay('300');

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame('80.00', $this->payments->credit($this->school)['available']);

        // With nothing owed, all of it is credit.
        $this->pay('100');
        $this->assertSame('180.00', $this->payments->credit($this->school)['available']);
    }

    public function test_credit_already_held_is_taken_off_before_the_new_payment(): void
    {
        $returned = $this->invoice('20');                 // 220, paid then cancelled: its money back as credit
        $this->pay('220', $returned);
        app(CancellationService::class)->cancel($returned, $this->owner, 'كُتب الوزن خطأ');
        $owing = $this->invoice('30');                   // 330; the 220 credit went to it on delivery
        $this->assertSame('220.00', $owing->fresh()->paid);

        $this->pay('110');

        $this->assertSame(InvoiceStatus::Paid, $owing->fresh()->status);
        $this->assertSame('0.00', $this->payments->credit($this->school)['available']);
    }

    public function test_the_same_payment_sent_twice_is_one_and_belongs_to_its_sender(): void
    {
        $this->invoice('20');
        $token = (string) Str::uuid();

        $payment = $this->pay('100', token: $token);
        $this->assertTrue($payment->is($this->pay('100', token: $token)));
        $this->assertSame(1, Payment::query()->where('customer_id', $this->school->id)->count());

        $this->assertThrows(fn () => $this->pay('100', by: $this->owner, token: $token), ValidationException::class);
    }

    public function test_a_transfer_waits_for_confirmation_unless_its_recorder_may_confirm(): void
    {
        $this->invoice('20');

        $this->assertSame(PaymentStatus::Pending, $this->pay('100', method: PaymentMethod::Transfer)->status);
        $this->assertSame(PaymentStatus::Confirmed, $this->pay('100', method: PaymentMethod::Transfer, by: $this->owner)->status);
    }

    public function test_only_whoever_records_payments_takes_one_and_only_from_an_institution(): void
    {
        $this->assertThrows(fn () => $this->pay('100', by: User::factory()->create()->assignRole(DefaultRole::ProductionManager)), AuthorizationException::class);
        $this->assertThrows(fn () => $this->pay('100', institution: Customer::factory()->create()), ValidationException::class);

        // An archived institution still pays its debts.
        $this->school->update(['is_active' => false]);
        $this->pay('100');

        $this->assertSame('100.00', $this->payments->credit($this->school)['available']);
    }

    public function test_another_institutions_invoice_cannot_be_chosen(): void
    {
        $theirs = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00']);

        try {
            $this->pay('100', $theirs);
            $this->fail("Another institution's invoice was chosen.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }
    }

    // ---- The screen ----------------------------------------------------------------

    public function test_the_payment_page_opened_from_an_invoice_pays_it_after_a_review(): void
    {
        $older = $this->invoice('20');
        $invoice = $this->invoice('30');

        $page = Livewire::actingAs($this->cashier)->withQueryParams(['invoice' => (string) $invoice->id])
            ->test(PaymentPage::class, ['customer' => $this->school])
            ->assertSet('firstInvoice', (string) $invoice->id)
            ->assertSet('amount', '330.00')
            ->assertSee('550.00')                // owed: 220 + 330
            ->set('amount', '400')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee('تُسدَّد')
            ->assertSee('70.00');                // the rest to the older invoice

        $this->assertSame(0, Payment::count());

        $page->call('record')->assertHasNoErrors()->assertRedirect(route('invoices.show', $invoice));

        $this->assertSame([InvoiceStatus::Paid, '70.00'], [$invoice->fresh()->status, $older->fresh()->paid]);
    }

    public function test_a_payment_opened_without_an_invoice_returns_to_the_statement(): void
    {
        $invoice = $this->invoice('30');

        Livewire::actingAs($this->cashier)
            ->test(PaymentPage::class, ['customer' => $this->school])
            ->set('amount', '330')
            ->call('review')
            ->call('record')
            ->assertHasNoErrors()
            ->assertRedirect(route('institutions.statement', $this->school));

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_the_payment_page_says_what_is_wrong_under_its_field(): void
    {
        $this->invoice('20');

        Livewire::actingAs($this->cashier)->test(PaymentPage::class, ['customer' => $this->school])
            ->set('amount', '0')
            ->call('review')
            ->assertHasErrors('amount')
            ->set('amount', '50')
            ->set('method', 'transfer')
            ->call('review')
            ->assertHasErrors('transferMethodId')
            ->set('firstInvoice', '999')
            ->set('method', 'cash')
            ->call('review')
            ->assertHasErrors('firstInvoice')
            ->call('record');   // not reviewed: nothing happens

        $this->assertSame(0, Payment::count());
    }

    public function test_the_payment_page_is_for_institutions_and_whoever_records_payments(): void
    {
        $this->actingAs($this->cashier)->get(route('institutions.payments.create', $this->school))->assertOk();
        $this->actingAs($this->cashier)->get(route('institutions.payments.create', Customer::factory()->create()))->assertNotFound();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Accountant))->get(route('institutions.payments.create', $this->school))->assertForbidden();
    }

    public function test_what_the_page_holds_for_the_server_stays_there(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->cashier)->test(PaymentPage::class, ['customer' => $this->school])->set('customerId', 999);
    }

    public function test_an_owing_institution_invoice_and_the_customers_list_lead_to_the_payment(): void
    {
        $owing = $this->invoice('20');
        $link = route('institutions.payments.create', ['customer' => $this->school->id, 'invoice' => $owing->id]);

        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $owing])->assertSee('تسجيل دفعة');

        $this->pay('220', $owing);
        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $owing->fresh()])->assertDontSee('تسجيل دفعة');

        Livewire::actingAs($this->cashier)->test(CustomersIndex::class)
            ->assertSee(route('institutions.payments.create', $this->school));

        $this->assertStringContainsString('invoice='.$owing->id, $link);
    }
}
