<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Livewire\Institutions\Statement;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The receipt an institution's accountant keeps: proof that a payment was
 * received, and what it paid. Only for money that has arrived.
 */
class InstitutionPaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Customer $school;

    private TransferMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
    }

    /** An invoice for the school of $kilos × 11.00. */
    private function invoice(string $kilos): Invoice
    {
        $this->travel(1)->minutes();
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-18 12:00', $kilos, '11', '', (string) Str::uuid());

        return $orders->deliver($this->cashier, $order, $kilos, (string) Str::uuid());
    }

    private function pay(string $amount, PaymentMethod $method = PaymentMethod::Cash): Payment
    {
        return app(InstitutionPaymentService::class)->receive(
            $this->cashier,
            $this->school,
            $amount,
            $method,
            $method === PaymentMethod::Transfer ? $this->bank : null,
            $method === PaymentMethod::Transfer ? 'TX4401' : null,
            null,
            (string) Str::uuid(),
        );
    }

    public function test_the_receipt_says_who_paid_how_much_and_what_it_paid(): void
    {
        [$first, $second] = [$this->invoice('20'), $this->invoice('10')];   // 220, 110
        $payment = $this->pay('400');

        $this->actingAs($this->cashier)->get(route('institutions.payments.receipt', $payment))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertSeeInOrder([
                'إيصال قبض',
                'رقم الدفعة', (string) $payment->id,
                'من', 'مدرسة الشهداء',
                'استلمها', 'سامي',
                'المبلغ', '400.00 شيكل',
                'الدفع', 'نقدي',
                'سُدّد بها',
                'فاتورة '.$first->number, '220.00 شيكل',
                'فاتورة '.$second->number, '110.00 شيكل',
                'رصيد دائن لها', '70.00 شيكل',
            ]);
    }

    public function test_a_transfer_has_its_receipt_once_it_arrived(): void
    {
        $this->invoice('20');
        $transfer = $this->pay('220', PaymentMethod::Transfer);
        $this->actingAs($this->cashier);

        // Not yet confirmed: no receipt, nor a link to one.
        $this->get(route('institutions.payments.receipt', $transfer))->assertNotFound();
        Livewire::test(Statement::class, ['customer' => $this->school])->assertDontSee(route('institutions.payments.receipt', $transfer));

        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        app(PaymentService::class)->confirm($transfer, $owner);

        $this->get(route('institutions.payments.receipt', $transfer))->assertOk()->assertSee('TX4401');
        Livewire::test(Statement::class, ['customer' => $this->school])->assertSee(route('institutions.payments.receipt', $transfer));
    }

    public function test_only_institution_payments_and_only_for_who_sees_the_statement(): void
    {
        $this->invoice('20');
        $payment = $this->pay('100');

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))
            ->get(route('institutions.payments.receipt', $payment))
            ->assertForbidden();

        // A counter sale's payment has its invoice, not a receipt; nor has a flour fee, even for the owner.
        $sale = Payment::factory()->create(['customer_id' => null]);
        $this->actingAs($this->cashier)->get(route('institutions.payments.receipt', $sale))->assertNotFound();
        $fee = Payment::factory()->create(['customer_id' => Customer::factory()->create()->id]);
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Owner))->get(route('institutions.payments.receipt', $fee))->assertNotFound();
    }
}
