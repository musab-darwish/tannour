<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Enums\ToastType;
use App\Livewire\Concerns\PaysSuppliers;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\SupplierPaymentService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One purchase in full: the supplier and the paper's number, each line
 * with its price per unit, the payments made on it and what is still
 * owed. Paying it happens here (see PaysSuppliers), and cancelling it: a
 * reason, how the supplier gave the money back if it was paid, a review of
 * exactly what leaves the store, then the cancellation.
 */
class Show extends Component
{
    use PaysSuppliers {
        startPaying as private startPayingFromTrait;
    }
    use ShowsToasts;

    #[Locked]
    public int $purchaseId;

    #[Locked]
    public bool $cancelling = false;

    #[Locked]
    public bool $reviewingCancel = false;

    public string $cancelReason = '';

    public string $refundMethod = '';

    public string $refundShiftId = '';

    public string $refundReference = '';

    public function mount(Purchase $purchase): void
    {
        $this->purchaseId = $purchase->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize(Permission::ManagePurchases->value);
    }

    public function startCancelling(): void
    {
        if ($this->paymentPurchase()->isCancelled()) {
            return;
        }

        $this->resetCancellation();
        $this->resetPayment();
        $this->cancelling = true;

        // Back the way it was paid, by default: into one's own drawer if one has a shift open.
        $ownShift = $this->openShifts()->firstWhere('user_id', auth()->id());
        $this->refundMethod = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->refundShiftId = (string) ($ownShift?->id ?? $this->openShifts()->first()?->id ?? '');
    }

    public function stopCancelling(): void
    {
        $this->resetCancellation();
    }

    /**
     * Step one: check the form and the store, then say exactly what will
     * happen.
     */
    public function reviewCancel(PurchaseService $purchases): void
    {
        if (! $this->cancelling) {
            return;
        }

        $purchase = $this->paymentPurchase();
        $paid = bccomp($purchase->paid, '0', 2) > 0;
        $method = SupplierPaymentMethod::tryFrom($this->refundMethod);

        $this->validate([
            'cancelReason' => ['required', 'string', 'min:5', 'max:500'],
            'refundMethod' => [$paid ? 'required' : 'nullable', 'in:'.implode(',', array_column(SupplierPaymentMethod::cases(), 'value'))],
            'refundShiftId' => [$paid && $method === SupplierPaymentMethod::DrawerCash ? 'required' : 'nullable'],
            'refundReference' => [$paid && $method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
        ], attributes: [
            'cancelReason' => 'سبب الإلغاء',
            'refundMethod' => 'كيف ردّ المورد',
            'refundShiftId' => 'الوردية',
            'refundReference' => 'رقم حوالة الرد',
        ]);

        $short = $purchases->shortages($purchase);

        if ($short !== []) {
            throw ValidationException::withMessages(['cancelReason' => 'لا يكفي المخزن لإرجاع ما دخل بها: '.implode('، ', array_map(
                fn (array $line): string => $line['material']->name.' (فيه '.Numbers::trimDecimal($line['in_store']).' من '.Numbers::trimDecimal($line['needed']).')',
                $short,
            )).'. استُهلك في الإنتاج، فلا تُلغى.']);
        }

        $this->reviewingCancel = true;
    }

    public function backToCancel(): void
    {
        $this->reviewingCancel = false;
    }

    /**
     * Step two: cancel. The service checks everything again.
     */
    public function cancelPurchase(PurchaseService $purchases): void
    {
        if (! $this->reviewingCancel) {
            return;
        }

        $method = SupplierPaymentMethod::tryFrom($this->refundMethod);

        try {
            $purchase = $purchases->cancel(
                by: auth()->user(),
                purchase: $this->paymentPurchase(),
                reason: $this->cancelReason,
                refundMethod: $method,
                refundShift: $method === SupplierPaymentMethod::DrawerCash && ctype_digit($this->refundShiftId) ? Shift::query()->find((int) $this->refundShiftId) : null,
                reference: $this->refundReference,
            );
        } catch (ValidationException $exception) {
            $this->reviewingCancel = false;

            $fields = ['refund_method' => 'refundMethod', 'refund_shift' => 'refundShiftId', 'reference' => 'refundReference'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'cancelReason' => $messages])
                ->all());
        }

        $refund = $purchase->refund()->first();

        $this->resetCancellation();
        $this->toast("أُلغيت مشتريات {$purchase->number}، وخرجت بنودها من المخزن"
            .($refund !== null ? '، وردّ المورد '.Money::display($refund->amount) : '')
            .'.', ToastType::Warning);
    }

    public function render(SupplierPaymentService $payments): View
    {
        $purchase = Purchase::query()
            ->with([
                'supplier', 'recordedBy', 'cancelledBy', 'refund.shift.user',
                'items' => fn ($query) => $query->with('material')->orderBy('id'),
                'paymentAllocations' => fn ($query) => $query->with(['payment.recordedBy', 'payment.shift.user'])->orderBy('id'),
            ])
            ->findOrFail($this->purchaseId);

        $refundMethodEnum = SupplierPaymentMethod::tryFrom($this->refundMethod);

        return view('livewire.purchases.show', [
            'purchase' => $purchase,
            'canCancel' => ! $purchase->isCancelled(),
            'refundMethods' => SupplierPaymentMethod::cases(),
            'refundShifts' => $this->cancelling ? $this->openShifts() : collect(),
            'refundShift' => $this->reviewingCancel && $refundMethodEnum === SupplierPaymentMethod::DrawerCash && ctype_digit($this->refundShiftId)
                ? Shift::query()->with('user')->find((int) $this->refundShiftId)
                : null,
            'refundMethodEnum' => $refundMethodEnum,
            'normalizedRefundReference' => $refundMethodEnum === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($this->refundReference) : null,
            ...$this->paymentViewData($payments),
        ])->title("مشتريات {$purchase->number}");
    }

    /** Opening the payment form closes the cancel form. */
    public function startPaying(SupplierPaymentService $payments): void
    {
        $this->resetCancellation();
        $this->startPayingFromTrait($payments);
    }

    protected function paymentSupplier(): Supplier
    {
        return $this->paymentPurchase()->supplier;
    }

    protected function paymentPurchase(): Purchase
    {
        return Purchase::query()->with('supplier')->findOrFail($this->purchaseId);
    }

    private function resetCancellation(): void
    {
        $this->reset('cancelling', 'reviewingCancel', 'cancelReason', 'refundMethod', 'refundShiftId', 'refundReference');
        $this->resetValidation();
    }
}
