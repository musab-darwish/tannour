<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Invoices\Show;
use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\PaymentService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * A transfer an institution said it sent, that never arrived: rejected
 * with a reason, its number kept taken, its invoices free to be paid.
 */
class PaymentRejectionTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $payments;

    private User $cashier;

    private User $accountant;

    private TransferMethod $bank;

    private Invoice $invoice;

    private Payment $pending;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->payments = app(PaymentService::class);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->accountant = User::factory()->create(['name' => 'منى'])->assignRole(DefaultRole::Accountant);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->invoice = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00']);
        $this->pending = $this->payments->receive($this->cashier, '100.00', PaymentMethod::Transfer, [$this->invoice->id => '100.00'], $this->bank, 'TX5000', confirmed: false);
    }

    public function test_a_rejected_transfer_frees_its_invoice_and_keeps_its_number(): void
    {
        $rejected = $this->payments->reject($this->pending, $this->accountant, '  لا يوجد تحويل بهذا الرقم في البنك  ');

        $this->assertSame(PaymentStatus::Rejected, $rejected->status);
        $this->assertSame($this->accountant->id, $rejected->fresh()->rejected_by);
        $this->assertSame('لا يوجد تحويل بهذا الرقم في البنك', $rejected->rejected_reason);
        $this->assertNull($rejected->fresh()->confirmed_at);
        $this->assertSame([InvoiceStatus::Unpaid, '0.00'], [$this->invoice->fresh()->status, $this->invoice->fresh()->paid]);

        // The number stays taken...
        try {
            $this->payments->receive($this->cashier, '100.00', PaymentMethod::Transfer, [$this->invoice->id => '100.00'], $this->bank, 'tx-5000');
            $this->fail('A rejected transfer number was used again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }

        // ...and the invoice can be paid another way, in full.
        Shift::factory()->for($this->cashier)->create();
        $this->payments->receive($this->cashier, '100.00', PaymentMethod::Cash, [$this->invoice->id => '100.00']);

        $this->assertSame(InvoiceStatus::Paid, $this->invoice->fresh()->status);
    }

    public function test_the_rejection_is_logged_with_its_reason(): void
    {
        $this->payments->reject($this->pending, $this->accountant, 'رقم الحوالة خطأ');

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::PaymentRejected->value)->sole());

        $this->assertSame('منى', $entry->actorName());
        $this->assertSame('warning', $entry->tone());
        $this->assertContains('رقم الحوالة خطأ', array_column($entry->changes(), 'new'));
        $this->assertContains('TX5000', array_column($entry->changes(), 'new'));
    }

    public function test_a_decision_on_a_transfer_is_final(): void
    {
        $this->payments->reject($this->pending, $this->accountant, 'رقم الحوالة خطأ');

        foreach ([
            fn () => $this->payments->confirm($this->pending, $this->accountant),
            fn () => $this->payments->reject($this->pending, $this->accountant, 'مرة ثانية'),
        ] as $again) {
            try {
                $again();
                $this->fail('A rejected transfer was decided on again.');
            } catch (ValidationException $exception) {
                $this->assertSame('هذه الحوالة مرفوضة من قبل.', $exception->errors()['payment'][0]);
            }
        }

        $confirmed = $this->payments->receive($this->cashier, '5.00', PaymentMethod::Transfer, [Invoice::factory()->forInstitution()->create(['subtotal' => '5.00', 'total' => '5.00'])->id => '5.00'], $this->bank, 'TX6000');
        $this->assertThrows(fn () => $this->payments->reject($confirmed, $this->accountant, 'وصلت فعلاً'), ValidationException::class);
    }

    public function test_only_whoever_confirms_transfers_rejects_them_and_with_a_reason(): void
    {
        $this->assertThrows(fn () => $this->payments->reject($this->pending, $this->cashier, 'لم تصل الحوالة'), AuthorizationException::class);
        $this->assertThrows(fn () => $this->payments->reject($this->pending, $this->accountant, ' لا '), ValidationException::class);

        $this->assertSame(PaymentStatus::Pending, $this->pending->fresh()->status);
    }

    public function test_an_invoice_whose_transfer_was_rejected_can_be_cancelled(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cancellations = app(CancellationService::class);

        // Waiting, it blocks the cancellation; rejected, it no longer does.
        $this->assertThrows(fn () => $cancellations->cancel($this->invoice, $owner, 'أُلغي الطلب بالخطأ'), ValidationException::class);

        $this->payments->reject($this->pending, $this->accountant, 'رقم الحوالة خطأ');
        $cancellations->cancel($this->invoice, $owner, 'أُلغي الطلب بالخطأ');

        $this->assertSame(InvoiceStatus::Cancelled, $this->invoice->fresh()->status);
    }

    public function test_the_database_keeps_a_rejection_whole_and_final(): void
    {
        $row = fn () => DB::table('payments')->where('id', $this->pending->id);

        // Rejected needs who and why; an unknown status is refused.
        $this->assertThrows(fn () => $row()->update(['status' => 'rejected', 'rejected_at' => now(), 'rejected_by' => $this->accountant->id]), QueryException::class);
        $this->assertThrows(fn () => $row()->update(['status' => 'lost']), QueryException::class);

        $this->payments->reject($this->pending, $this->accountant, 'رقم الحوالة خطأ');

        $this->assertThrows(fn () => $row()->update(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $this->accountant->id, 'rejected_at' => null, 'rejected_by' => null, 'rejected_reason' => null]), QueryException::class);
        $this->assertThrows(fn () => $row()->update(['rejected_reason' => 'سبب آخر']), QueryException::class);

        // The model refuses it too.
        $this->expectException(LogicException::class);
        $this->pending->fresh()->update(['rejected_reason' => 'سبب آخر']);
    }

    public function test_the_invoice_shows_the_rejected_transfer_and_why(): void
    {
        $this->payments->reject($this->pending, $this->accountant, 'لا يوجد تحويل بهذا الرقم');

        Livewire::actingAs($this->accountant)->test(Show::class, ['invoice' => $this->invoice])
            ->assertSee('مرفوضة')
            ->assertSee('رفضها منى: لا يوجد تحويل بهذا الرقم');
    }
}
