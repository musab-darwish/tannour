<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Invoices\Show;
use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\PaymentService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Shift $shift;

    private TransferMethod $bank;

    private CancellationService $cancellations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = app(ShiftService::class)->open($this->cashier, '100.00');

        $bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);

        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->cancellations = app(CancellationService::class);
        $this->actingAs($this->owner);
    }

    private function sale(string $kg = '2', ?string $reference = null): Invoice
    {
        return app(SaleService::class)->sellDirect(
            $this->cashier,
            (string) Str::uuid(),
            $kg,
            $reference !== null ? PaymentMethod::Transfer : PaymentMethod::Cash,
            $reference !== null ? $this->bank : null,
            $reference,
        );
    }

    // ---- Cancelling ---------------------------------------------------------------------

    public function test_a_cash_sale_is_cancelled_with_its_money_given_back_from_a_drawer(): void
    {
        $invoice = $this->sale('2');   // 13.00 cash

        $cancelled = $this->cancellations->cancel($invoice, $this->owner, 'الوزن كُتب خطأ', PaymentMethod::Cash, $this->shift);

        $this->assertSame(InvoiceStatus::Cancelled, $cancelled->status);
        $this->assertSame((string) $invoice->number, (string) $cancelled->number);
        $this->assertSame('الوزن كُتب خطأ', $cancelled->cancelled_reason);
        $this->assertTrue($cancelled->cancelledBy->is($this->owner));
        $this->assertSame('0.00', $cancelled->paid);

        $refund = $cancelled->payments()->where('kind', PaymentKind::Refund)->sole();
        $this->assertSame('13.00', $refund->amount);
        $this->assertSame($this->shift->id, $refund->shift_id);

        // The drawer gave the money back: expected cash is back to the opening.
        $this->assertSame('100.00', app(ShiftService::class)->expectedCash($this->shift));
    }

    public function test_a_transfer_sale_can_be_refunded_by_transfer_and_its_number_stays_taken(): void
    {
        $invoice = $this->sale('2', 'TX-5001');

        $this->cancellations->cancel($invoice, $this->owner, 'الزبون أعاد الخبز', PaymentMethod::Transfer, transferMethod: $this->bank, reference: 'OUT-1');

        $this->assertSame('OUT1', $invoice->payments()->where('kind', PaymentKind::Refund)->sole()->reference);

        try {
            $this->sale('1', 'TX5001');
            $this->fail('A cancelled invoice\'s transfer number was used again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }
    }

    public function test_cancelling_needs_the_permission_and_a_reason(): void
    {
        $invoice = $this->sale();

        try {
            $this->cancellations->cancel($invoice, $this->cashier, 'خطأ في الوزن', PaymentMethod::Cash, $this->shift);
            $this->fail('A cashier cancelled without the permission.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->cancellations->cancel($invoice, $this->owner, 'خطأ', PaymentMethod::Cash, $this->shift);
            $this->fail('Cancelled without a real reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        // Granted to one person, it works for them.
        $this->cashier->givePermissionTo(Permission::CancelInvoices);
        $this->cancellations->cancel($invoice, $this->cashier->fresh(), 'خطأ في الوزن', PaymentMethod::Cash, $this->shift);

        $this->assertTrue($invoice->fresh()->isCancelled());
    }

    public function test_a_paid_invoice_needs_a_way_to_give_the_money_back(): void
    {
        $invoice = $this->sale();

        $refused = [
            'refund_method' => [null, null],
            'refund_shift' => [PaymentMethod::Cash, null],
        ];

        foreach ($refused as $field => [$method, $shift]) {
            try {
                $this->cancellations->cancel($invoice, $this->owner, 'خطأ في الوزن', $method, $shift);
                $this->fail("Cancelled without [{$field}].");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        // A drawer that is closed, or left open from another day, pays nothing out.
        $closed = Shift::factory()->closed()->create();

        try {
            $this->cancellations->cancel($invoice, $this->owner, 'خطأ في الوزن', PaymentMethod::Cash, $closed);
            $this->fail('Refunded from a closed shift.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund_shift', $exception->errors());
        }

        $this->assertFalse($invoice->fresh()->isCancelled());
        $this->assertSame(0, Payment::query()->where('kind', PaymentKind::Refund)->count());
    }

    public function test_an_invoice_is_cancelled_once(): void
    {
        $invoice = $this->sale();
        $this->cancellations->cancel($invoice, $this->owner, 'خطأ في الوزن', PaymentMethod::Cash, $this->shift);

        $this->expectException(ValidationException::class);
        $this->cancellations->cancel($invoice, $this->owner, 'خطأ في الوزن', PaymentMethod::Cash, $this->shift);
    }

    public function test_an_invoice_with_a_pending_transfer_waits(): void
    {
        $invoice = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00']);
        app(PaymentService::class)->receive($this->cashier, '100.00', PaymentMethod::Transfer, [$invoice->id => '100.00'], $this->bank, 'TX7000', confirmed: false);

        try {
            $this->cancellations->cancel($invoice, $this->owner, 'طلب ملغى');
            $this->fail('Cancelled with a pending transfer.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('بانتظار التأكيد', $exception->errors()['reason'][0]);
        }
    }

    public function test_an_unpaid_invoice_is_cancelled_without_a_refund(): void
    {
        $invoice = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00']);

        $this->cancellations->cancel($invoice, $this->owner, 'الطلب أُلغي');

        $this->assertTrue($invoice->fresh()->isCancelled());
        $this->assertSame(0, Payment::count());
    }

    public function test_a_cancellation_is_logged(): void
    {
        $invoice = $this->sale();
        $this->cancellations->cancel($invoice, $this->owner, 'الوزن كُتب خطأ', PaymentMethod::Cash, $this->shift);

        $activity = Activity::where('description', ActivityDescription::InvoiceCancelled->value)->sole();
        $rows = collect((new ActivityEntry($activity))->changes())->keyBy('label');

        $this->assertTrue($activity->causer->is($this->owner));
        $this->assertSame('13.00 ₪', $rows['المبلغ المردود']['new']);
        $this->assertSame('نقدي', $rows['طريقة الدفع']['new']);
        $this->assertSame('الوزن كُتب خطأ', $rows['السبب']['new']);
    }

    // ---- The screen -------------------------------------------------------------------------------

    public function test_the_invoice_page_cancels_after_a_review(): void
    {
        $invoice = $this->sale();

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->assertSet('refundMethod', 'cash')
            ->assertSet('refundShiftId', (string) $this->shift->id)   // the only open drawer
            ->set('reason', 'الوزن كُتب خطأ')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee('نقداً من درج وردية سامي')
            ->assertSee('لا يمكن التراجع عن الإلغاء')
            ->call('cancel')
            ->assertDispatched('toast', message: "أُلغيت الفاتورة {$invoice->number}، ورُدّ 13.00 ₪ نقداً.", type: 'success')
            ->assertSee('ملغاة')
            ->assertDontSee('إلغاء الفاتورة');

        $this->assertTrue($invoice->fresh()->isCancelled());
    }

    public function test_a_transfer_sale_offers_to_refund_by_transfer(): void
    {
        $invoice = $this->sale('2', 'TX-5001');

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->assertSet('refundMethod', 'transfer')
            ->set('reason', 'الزبون أعاد الخبز')
            ->call('review')
            ->assertHasErrors(['transferMethodId', 'reference']);
    }

    public function test_the_browser_cannot_skip_the_review_or_cancel_without_the_permission(): void
    {
        $invoice = $this->sale();

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->set('reason', 'الوزن كُتب خطأ')
            ->call('cancel');

        $this->assertFalse($invoice->fresh()->isCancelled());

        // The cashier sees their invoice, but no cancel button.
        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $invoice])
            ->assertDontSee('إلغاء الفاتورة')
            ->call('startCancelling')
            ->assertForbidden();
    }

    public function test_whoever_may_cancel_finds_every_invoice(): void
    {
        $invoice = $this->sale();
        $supervisor = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $supervisor->givePermissionTo(Permission::CancelInvoices);

        $this->actingAs($supervisor)->get(route('invoices.show', $invoice))->assertOk()->assertSee('إلغاء الفاتورة');
    }
}
