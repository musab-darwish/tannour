<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Transfers\Pending;
use App\Livewire\Transfers\WaitingCount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\PaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The accountant's page for transfers institutions said they sent:
 * "arrived" or "never arrived", oldest first, and what was decided lately.
 */
class PendingTransfersTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $payments;

    private User $cashier;

    private User $accountant;

    private TransferMethod $bank;

    private Customer $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 08:00', 'Asia/Gaza'));

        $this->payments = app(PaymentService::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->accountant = User::factory()->create(['name' => 'منى'])->assignRole(DefaultRole::Accountant);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
    }

    private function invoice(string $total): Invoice
    {
        return Invoice::factory()->forInstitution($this->school)->create(['subtotal' => $total, 'total' => $total]);
    }

    /**
     * @param  array<int, string>  $allocations
     */
    private function waiting(string $amount, array $allocations, string $reference): Payment
    {
        return $this->payments->receive($this->cashier, $amount, PaymentMethod::Transfer, $allocations, $this->bank, $reference, $this->school, confirmed: false);
    }

    public function test_the_accountant_sees_what_waits_oldest_first_and_what_it_is_for(): void
    {
        $invoice = $this->invoice('300.00');
        $this->waiting('500.00', [$invoice->id => '300.00'], 'TX1000');
        $this->travel(2)->days();
        $this->waiting('80.00', [], 'TX2000');

        Livewire::actingAs($this->accountant)->test(Pending::class)
            ->assertSeeInOrder(['TX1000', 'TX2000'])
            ->assertSeeText('فاتورة '.$invoice->number)
            ->assertSee('رصيد للمؤسسة')
            ->assertSee('سامي')
            ->assertSee('الآن')
            ->assertSee('منذ يومين');

        // The sidebar counts them, for whoever confirms transfers only.
        $this->actingAs($this->accountant)->get(route('transfers.pending'))->assertOk()->assertSee('2 بانتظار التأكيد');
        $this->actingAs($this->cashier)->get(route('home'))->assertDontSee('تحويلات بانتظار التأكيد');
    }

    public function test_a_transfer_that_arrived_is_confirmed_and_settles_its_invoice(): void
    {
        $invoice = $this->invoice('300.00');
        $transfer = $this->waiting('300.00', [$invoice->id => '300.00'], 'TX1000');

        $count = Livewire::actingAs($this->accountant)->test(WaitingCount::class)->assertSee('1 بانتظار التأكيد');

        $page = Livewire::actingAs($this->accountant)->test(Pending::class)
            ->call('confirm', $transfer->id)
            ->assertDispatched('toast')
            ->assertDispatched('transfers-decided')
            ->assertDontSee('TX1000');

        // The sidebar's number follows at once.
        $count->dispatch('transfers-decided')->assertDontSee('بانتظار التأكيد');

        $this->assertSame(PaymentStatus::Confirmed, $transfer->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);

        // Pressed again from a stale page: nothing changes, and it says so.
        $page->call('confirm', $transfer->id)->assertDispatched('toast');
        $this->assertSame($this->accountant->id, $transfer->fresh()->confirmed_by);
    }

    public function test_a_transfer_that_never_arrived_is_rejected_with_a_reason(): void
    {
        $invoice = $this->invoice('300.00');
        $transfer = $this->waiting('300.00', [$invoice->id => '300.00'], 'TX1000');

        Livewire::actingAs($this->accountant)->test(Pending::class)
            ->call('startRejecting', $transfer->id)
            ->assertSet('rejectingId', $transfer->id)
            ->assertSee('المتأخرة اتركها معلّقة')
            ->set('rejectReason', 'لا')
            ->call('reject')
            ->assertHasErrors('rejectReason')
            ->set('rejectReason', 'لا يوجد تحويل بهذا الرقم في كشف البنك')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertDispatched('toast')
            ->assertSet('rejectingId', null);

        $this->assertSame(PaymentStatus::Rejected, $transfer->fresh()->status);
        $this->assertSame('300.00', app(PaymentService::class)->openAmount($invoice->fresh()));
    }

    public function test_the_transfer_being_rejected_is_set_by_the_server_only(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->accountant)->test(Pending::class)->set('rejectingId', 1);
    }

    public function test_the_recent_tab_shows_what_was_decided_this_week(): void
    {
        $confirmed = $this->waiting('100.00', [], 'TX1000');
        $rejected = $this->waiting('200.00', [], 'TX2000');
        $old = $this->waiting('300.00', [], 'TX3000');
        $this->payments->reject($old, $this->accountant, 'رقم الحوالة خطأ قديماً');

        $this->travel(8)->days();
        $this->travel(1)->minutes();
        $this->payments->confirm($confirmed, $this->accountant);
        $this->payments->reject($rejected, $this->accountant, 'لا يوجد تحويل بهذا الرقم');

        // Confirmed by whoever recorded it: no one waited, so it is no decision here.
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->payments->receive($owner, '50.00', PaymentMethod::Transfer, [], $this->bank, 'TX4000', $this->school);

        Livewire::actingAs($this->accountant)->test(Pending::class)
            ->set('show', 'recent')
            ->assertSee('TX1000')
            ->assertSee('أكّدها منى')
            ->assertSee('TX2000')
            ->assertSee('رفضها منى')
            ->assertSee('لا يوجد تحويل بهذا الرقم')
            ->assertDontSee('TX3000')
            ->assertDontSee('TX4000');
    }

    public function test_the_page_is_for_whoever_confirms_transfers(): void
    {
        $this->actingAs($this->cashier)->get(route('transfers.pending'))->assertForbidden();
        Livewire::actingAs($this->cashier)->test(Pending::class)->assertForbidden();
    }
}
