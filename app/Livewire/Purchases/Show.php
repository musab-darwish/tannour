<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Purchase;
use App\Models\Shift;
use App\Services\PaymentService;
use App\Services\ShiftService;
use App\Services\SupplierPaymentService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One purchase in full: the supplier and the paper's number, each line
 * with its price per unit, the payments made on it and what is still
 * owed. Paying it happens here too: how much and from where, a review of
 * exactly what will happen, then the payment. Cancelling comes in 4.8.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $purchaseId;

    #[Locked]
    public bool $paying = false;

    #[Locked]
    public bool $reviewingPayment = false;

    /** One per payment: a double click pays once. */
    #[Locked]
    public string $payToken = '';

    public string $payAmount = '';

    public string $payMethod = '';

    public string $payShiftId = '';

    public string $payReference = '';

    public string $payNote = '';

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

    public function startPaying(): void
    {
        $purchase = $this->purchase();

        if ($purchase->isCancelled() || bccomp($purchase->due(), '0', 2) <= 0) {
            return;
        }

        $this->resetPayment();
        $this->paying = true;
        $this->payToken = (string) Str::uuid();
        $this->payAmount = Numbers::trimDecimal($purchase->due());

        // Cash from one's own drawer when one has a shift open; otherwise from outside it.
        $ownShift = $this->openShifts()->firstWhere('user_id', auth()->id());
        $this->payMethod = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->payShiftId = (string) ($ownShift?->id ?? $this->openShifts()->first()?->id ?? '');
    }

    public function stopPaying(): void
    {
        $this->resetPayment();
    }

    /**
     * Step one: check the form, then say exactly what will happen.
     */
    public function reviewPayment(ShiftService $shifts): void
    {
        if (! $this->paying) {
            return;
        }

        $this->payAmount = Numbers::normalizeDigits(trim($this->payAmount));
        $method = SupplierPaymentMethod::tryFrom($this->payMethod);

        $this->validate([
            'payAmount' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'],
            'payMethod' => ['required', 'in:'.implode(',', array_column(SupplierPaymentMethod::cases(), 'value'))],
            'payShiftId' => [$method === SupplierPaymentMethod::DrawerCash ? 'required' : 'nullable'],
            'payReference' => [$method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
            'payNote' => ['nullable', 'string', 'max:200'],
        ], attributes: [
            'payAmount' => 'المبلغ',
            'payMethod' => 'طريقة الدفع',
            'payShiftId' => 'الوردية',
            'payReference' => 'رقم الحوالة',
            'payNote' => 'الملاحظة',
        ]);

        $due = $this->purchase()->due();

        if (bccomp($this->payAmount, $due, 2) > 0) {
            throw ValidationException::withMessages(['payAmount' => 'المستحق على هذه الفاتورة '.Money::display($due).' فقط.']);
        }

        // Said now, not only when paying: the drawer cannot give more than it holds.
        if ($method === SupplierPaymentMethod::DrawerCash) {
            $shift = $this->openShifts()->firstWhere('id', (int) $this->payShiftId);

            if ($shift === null) {
                throw ValidationException::withMessages(['payShiftId' => 'اختر وردية مفتوحة اليوم.']);
            }

            $inDrawer = $shifts->expectedCash($shift);

            if (bccomp($this->payAmount, $inDrawer, 2) > 0) {
                throw ValidationException::withMessages(['payShiftId' => 'في درج وردية '.$shift->user->name.' '.Money::display($inDrawer).' فقط.']);
            }
        }

        $this->reviewingPayment = true;
    }

    public function backToPayment(): void
    {
        $this->reviewingPayment = false;
    }

    /**
     * Step two: pay. The service checks everything again.
     */
    public function pay(SupplierPaymentService $payments): void
    {
        if (! $this->reviewingPayment) {
            return;
        }

        $purchase = $this->purchase();
        $method = SupplierPaymentMethod::from($this->payMethod);

        try {
            $payment = $payments->pay(
                by: auth()->user(),
                supplier: $purchase->supplier,
                amount: $this->payAmount,
                method: $method,
                requestToken: $this->payToken,
                purchase: $purchase,
                shift: $method === SupplierPaymentMethod::DrawerCash && ctype_digit($this->payShiftId) ? Shift::query()->find((int) $this->payShiftId) : null,
                reference: $this->payReference,
                note: $this->payNote,
            );
        } catch (ValidationException $exception) {
            $this->reviewingPayment = false;

            $fields = ['amount' => 'payAmount', 'shift' => 'payShiftId', 'reference' => 'payReference', 'note' => 'payNote', 'request' => 'payAmount'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'payAmount' => $messages])
                ->all());
        }

        $this->resetPayment();
        $this->toast('دُفع '.Money::display($payment->amount)." للمورد {$purchase->supplier->name}.");
    }

    public function render(): View
    {
        $purchase = Purchase::query()
            ->with([
                'supplier', 'recordedBy', 'cancelledBy',
                'items' => fn ($query) => $query->with('material')->orderBy('id'),
                'paymentAllocations' => fn ($query) => $query->with(['payment.recordedBy', 'payment.shift.user'])->orderBy('id'),
            ])
            ->findOrFail($this->purchaseId);

        $method = SupplierPaymentMethod::tryFrom($this->payMethod);

        return view('livewire.purchases.show', [
            'purchase' => $purchase,
            'canPay' => ! $purchase->isCancelled() && bccomp($purchase->due(), '0', 2) > 0,
            'methods' => SupplierPaymentMethod::cases(),
            'openShifts' => $this->paying ? $this->openShifts() : collect(),
            'payShift' => $this->reviewingPayment && $method === SupplierPaymentMethod::DrawerCash && ctype_digit($this->payShiftId)
                ? Shift::query()->with('user')->find((int) $this->payShiftId)
                : null,
            'payMethodEnum' => $method,
            'normalizedReference' => $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($this->payReference) : null,
        ])->title("مشتريات {$purchase->number}");
    }

    /**
     * Shifts whose drawer cash can be paid from: open, and opened today.
     *
     * @return Collection<int, Shift>
     */
    private function openShifts(): Collection
    {
        return Shift::query()->open()->with('user')->where('opened_at', '>=', today())->orderBy('opened_at')->get();
    }

    private function resetPayment(): void
    {
        $this->reset('paying', 'reviewingPayment', 'payToken', 'payAmount', 'payMethod', 'payShiftId', 'payReference', 'payNote');
        $this->resetValidation();
    }

    private function purchase(): Purchase
    {
        return Purchase::query()->with('supplier')->findOrFail($this->purchaseId);
    }
}
