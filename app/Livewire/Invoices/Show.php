<?php

namespace App\Livewire\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Services\CancellationService;
use App\Services\WhatsAppService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One invoice in full: its lines, amounts, payments, prints and, if it was
 * cancelled, by whom and why.
 *
 * Cancelling happens here too, for whoever may: a reason, how the money
 * goes back, a review of exactly what will happen, then the cancellation.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $invoiceId;

    #[Locked]
    public bool $cancelling = false;

    #[Locked]
    public bool $reviewing = false;

    public string $reason = '';

    /** An institution's money given back as its credit: no money moves. */
    public const string TO_CREDIT = 'credit';

    /** cash, transfer, or (an institution's invoice) credit. */
    public string $refundMethod = 'cash';

    public string $refundShiftId = '';

    public string $transferMethodId = '';

    public string $reference = '';

    public function mount(Invoice $invoice): void
    {
        $this->invoiceId = $invoice->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->invoice());
    }

    public function startCancelling(): void
    {
        $invoice = $this->invoice();
        Gate::authorize('cancel', $invoice);

        if ($invoice->isCancelled()) {
            return;
        }

        $this->resetCancellation();
        $this->cancelling = true;

        // An institution's money stays with it as credit, by default: it is
        // usually delivered again at once. Anyone else's goes back the way
        // it came, and cash from the canceller's own drawer when they have
        // an open shift.
        $this->refundMethod = $invoice->type === InvoiceType::Institution
            ? self::TO_CREDIT
            : $invoice->payments()->where('kind', PaymentKind::Payment)->first()?->method->value ?? PaymentMethod::Cash->value;
        $this->refundShiftId = (string) ($this->openShifts()->firstWhere('user_id', auth()->id())->id ?? $this->openShifts()->first()->id ?? '');
    }

    public function stopCancelling(): void
    {
        $this->resetCancellation();
    }

    /**
     * Step one: check the form, then say exactly what will happen.
     */
    public function review(): void
    {
        $invoice = $this->invoice();
        Gate::authorize('cancel', $invoice);

        $paid = bccomp($invoice->paid, '0', 2) > 0;
        $ways = $invoice->type === InvoiceType::Institution ? 'in:credit,cash,transfer' : 'in:cash,transfer';

        $this->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'refundMethod' => [$paid ? 'required' : 'nullable', $ways],
            'refundShiftId' => [$paid && $this->refundMethod === 'cash' ? 'required' : 'nullable'],
            'transferMethodId' => [$paid && $this->refundMethod === 'transfer' ? 'required' : 'nullable'],
            'reference' => [$paid && $this->refundMethod === 'transfer' ? 'required' : 'nullable', 'string', 'max:60'],
        ], attributes: [
            'reason' => 'سبب الإلغاء',
            'refundMethod' => 'طريقة الرد',
            'refundShiftId' => 'الوردية',
            'transferMethodId' => 'تطبيق التحويل',
            'reference' => 'رقم حوالة الرد',
        ]);

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    /**
     * Step two: cancel. The service checks everything again.
     */
    public function cancel(CancellationService $cancellations): void
    {
        if (! $this->reviewing) {
            return;
        }

        // "credit" is no payment method: no money moves, the service keeps it as the institution's credit.
        $method = PaymentMethod::tryFrom($this->refundMethod);

        try {
            $invoice = $cancellations->cancel(
                invoice: $this->invoice(),
                canceller: auth()->user(),
                reason: $this->reason,
                refundMethod: $method,
                refundShift: $method === PaymentMethod::Cash && ctype_digit($this->refundShiftId) ? Shift::query()->find((int) $this->refundShiftId) : null,
                transferMethod: $method === PaymentMethod::Transfer && ctype_digit($this->transferMethodId) ? TransferMethod::query()->find((int) $this->transferMethodId) : null,
                reference: $method === PaymentMethod::Transfer ? $this->reference : null,
            );
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            $fields = ['refund_shift' => 'refundShiftId', 'transfer_method' => 'transferMethodId', 'refund_method' => 'refundMethod', 'amount' => 'reason', 'quantity' => 'reason'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $refunded = $invoice->payments()->where('kind', PaymentKind::Refund)->latest('id')->first();

        $deposit = $invoice->flourDeposit()->first();

        $this->resetCancellation();
        $this->toast("أُلغيت الفاتورة {$invoice->number}"
            .($refunded !== null ? '، ورُدّ '.Money::display($refunded->amount).' '.($refunded->method === PaymentMethod::Cash ? 'نقداً' : 'بالتحويل') : '')
            .($refunded === null && bccomp($invoice->paid, '0', 2) > 0 ? '، وعاد '.Money::display($invoice->paid).' رصيداً للمؤسسة' : '')
            .($deposit !== null ? "، وأُلغي إيصال الطحين {$deposit->receipt_number}. يُعاد ".Numbers::trimDecimal($deposit->flour_kg).' كغ طحين للزبون' : '')
            .($invoice->order_id !== null ? "، وعاد الطلب #{$invoice->order_id} جاهزاً للتسليم" : '')
            .'.');
    }

    public function render(): View
    {
        $invoice = $this->invoice()->load([
            'items', 'issuedBy', 'cancelledBy', 'customer', 'shift', 'flourDeposit', 'order',
            'payments' => fn ($query) => $query->with(['transferMethod', 'receivedBy', 'rejectedBy'])->orderBy('id'),
        ]);

        // A flour-service invoice opened a deposit: it goes with it, or, once
        // bread was taken from it, stays.
        $deposit = $invoice->flourDeposit;
        $mayCancel = ! $invoice->isCancelled() && Gate::allows('cancel', $invoice);

        return view('livewire.invoices.show', [
            'invoice' => $invoice,
            'deposit' => $deposit,
            // Checked here, not only in the policy: the owner passes every
            // policy check before it runs, a cancelled invoice included.
            'canCancel' => $mayCancel && ($deposit === null || $deposit->isUntouched()),
            'depositBlocksCancel' => $mayCancel && $deposit !== null && ! $deposit->isUntouched(),
            // An institution's delivery: cancelling it sends its order back to ready.
            'reopensOrder' => $mayCancel && $invoice->order?->invoice_id === $invoice->id,
            'canSeeOrder' => Gate::allows('manage', Order::class),
            // An institution's invoice, still standing, for whoever handles institutions: its WhatsApp message.
            'canSendWhatsApp' => $sendable = $invoice->type === InvoiceType::Institution && ! $invoice->isCancelled()
                && $invoice->customer !== null && Gate::allows('viewStatement', $invoice->customer),
            'whatsAppLink' => $sendable ? app(WhatsAppService::class)->invoiceLink($invoice) : null,
            'canPay' => $invoice->type === InvoiceType::Institution
                && in_array($invoice->status, [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid], true)
                && Gate::allows(Permission::RecordPayments->value),
            'openShifts' => $this->cancelling ? $this->openShifts() : collect(),
            'transferMethods' => $this->cancelling ? TransferMethod::query()->active()->orderBy('name')->get() : collect(),
            'refundShift' => $this->reviewing && ctype_digit($this->refundShiftId) ? Shift::query()->with('user')->find((int) $this->refundShiftId) : null,
            'refundTransferMethod' => $this->reviewing && ctype_digit($this->transferMethodId) ? TransferMethod::query()->find((int) $this->transferMethodId) : null,
        ])->title("فاتورة {$invoice->number}");
    }

    /**
     * Shifts whose drawer cash can be refunded from: open, and opened this working day.
     *
     * @return Collection<int, Shift>
     */
    private function openShifts(): Collection
    {
        return Shift::query()->usable()->with('user')->orderBy('opened_at')->get();
    }

    private function resetCancellation(): void
    {
        $this->reset('cancelling', 'reviewing', 'reason', 'refundMethod', 'refundShiftId', 'transferMethodId', 'reference');
        $this->resetValidation();
    }

    private function invoice(): Invoice
    {
        return Invoice::query()->findOrFail($this->invoiceId);
    }
}
