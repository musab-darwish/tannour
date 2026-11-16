<?php

namespace App\Livewire\Concerns;

use App\Enums\SupplierPaymentMethod;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Services\PaymentService;
use App\Services\ShiftService;
use App\Services\SupplierPaymentService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The payment form for a supplier, shared by the purchase page (paying that
 * purchase) and the supplier's statement (paying their oldest bills first):
 * how much and from where, a review of exactly what will happen and which
 * bills it settles, then the payment. Its view is the partial
 * livewire.partials.supplier-payment; the component using it must also use
 * ShowsToasts.
 */
trait PaysSuppliers
{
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

    /** Whom this page pays. */
    abstract protected function paymentSupplier(): Supplier;

    /** The one purchase this page pays, or null to pay the supplier's oldest bills first. */
    protected function paymentPurchase(): ?Purchase
    {
        return null;
    }

    public function startPaying(SupplierPaymentService $payments): void
    {
        $due = $this->paymentDue($payments);

        if (bccomp($due, '0', 2) <= 0) {
            return;
        }

        $this->resetPayment();
        $this->paying = true;
        $this->payToken = (string) Str::uuid();
        $this->payAmount = Numbers::trimDecimal($due);

        // Cash from one's own drawer when one has a shift open; otherwise from outside it.
        $ownShift = $this->openShifts()->firstWhere('user_id', auth()->id());
        $this->payMethod = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->payShiftId = (string) ($ownShift->id ?? $this->openShifts()->first()->id ?? '');
    }

    public function stopPaying(): void
    {
        $this->resetPayment();
    }

    /**
     * Step one: check the form, then say exactly what will happen.
     */
    public function reviewPayment(ShiftService $shifts, SupplierPaymentService $payments): void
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

        $due = $this->paymentDue($payments);

        if (bccomp($this->payAmount, $due, 2) > 0) {
            throw ValidationException::withMessages(['payAmount' => 'المستحق '.Money::display($due).' فقط.']);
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

        $supplier = $this->paymentSupplier();
        $method = SupplierPaymentMethod::from($this->payMethod);

        try {
            $payment = $payments->pay(
                by: auth()->user(),
                supplier: $supplier,
                amount: $this->payAmount,
                method: $method,
                requestToken: $this->payToken,
                purchase: $this->paymentPurchase(),
                shift: $method === SupplierPaymentMethod::DrawerCash && ctype_digit($this->payShiftId) ? Shift::query()->find((int) $this->payShiftId) : null,
                reference: $this->payReference,
                note: $this->payNote,
            );
        } catch (ValidationException $exception) {
            $this->reviewingPayment = false;

            $fields = ['amount' => 'payAmount', 'shift' => 'payShiftId', 'reference' => 'payReference', 'note' => 'payNote'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'payAmount' => $messages])
                ->all());
        }

        $this->resetPayment();
        $this->toast('دُفع '.Money::display($payment->amount)." للمورد {$supplier->name}.");
    }

    /**
     * What the payment partial needs.
     *
     * @return array<string, mixed>
     */
    protected function paymentViewData(SupplierPaymentService $payments): array
    {
        $method = SupplierPaymentMethod::tryFrom($this->payMethod);
        $due = $this->paymentDue($payments);

        return [
            'payDue' => $due,
            'canPay' => bccomp($due, '0', 2) > 0,
            'payMethods' => SupplierPaymentMethod::cases(),
            'openShifts' => $this->paying ? $this->openShifts() : collect(),
            'payShift' => $this->reviewingPayment && $method === SupplierPaymentMethod::DrawerCash && ctype_digit($this->payShiftId)
                ? Shift::query()->with('user')->find((int) $this->payShiftId)
                : null,
            'payMethodEnum' => $method,
            'normalizedReference' => $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($this->payReference) : null,
            'payPlan' => $this->reviewingPayment ? $payments->plan($this->paymentSupplier(), $this->payAmount, $this->paymentPurchase()) : [],
            'paySupplier' => $this->paymentSupplier(),
        ];
    }

    /** What may be paid here: the purchase's due, or everything the supplier is owed. */
    private function paymentDue(SupplierPaymentService $payments): string
    {
        $purchase = $this->paymentPurchase();

        // A purchase's page always has one; a supplier's statement never does.
        return match (true) {
            $purchase === null => $payments->due($this->paymentSupplier()),
            $purchase->isCancelled() => '0.00',
            default => $purchase->due(),
        };
    }

    /**
     * Shifts whose drawer cash can be paid from: open, and opened this working day.
     *
     * @return Collection<int, Shift>
     */
    private function openShifts(): Collection
    {
        return Shift::query()->usable()->with('user')->orderBy('opened_at')->get();
    }

    private function resetPayment(): void
    {
        $this->reset('paying', 'reviewingPayment', 'payToken', 'payAmount', 'payMethod', 'payShiftId', 'payReference', 'payNote');
        $this->resetValidation();
    }
}
