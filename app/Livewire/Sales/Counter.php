<?php

namespace App\Livewire\Sales;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Services\InitiativeBalanceService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The counter: a weight, a way to pay, save. Built for a long queue —
 * two taps for the usual sale (a weight button, then حفظ).
 *
 * The screen only proposes; SaleService decides. The total shown is the
 * same quote the service computes again when saving.
 */
#[Title('البيع')]
class Counter extends Component
{
    use ShowsToasts;

    /** Bank notes offered as one-tap "received" amounts for the change. */
    public const array NOTES = ['20', '50', '100', '200'];

    /** How many of the cashier's own latest invoices the screen lists, for reprinting. */
    public const int RECENT_INVOICES = 5;

    /**
     * One token per sale, made when the screen is ready for a new sale and
     * replaced only after one is saved. A double click or a resent request
     * carries the same token, and the service returns the first invoice.
     */
    #[Locked]
    public string $requestToken = '';

    /** Kilos, kept as text: a weight never passes through a float. */
    public string $quantity = '';

    /** The initiative sold from, at its subsidized price; empty: a usual sale. */
    public string $initiativeId = '';

    /** The buyer's ID number, for an initiative with a daily limit; never saved. */
    public string $personId = '';

    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

    /** What the customer handed over, for the change only; never saved. */
    public string $received = '';

    /** The discount fields are open (only for those who may give one). */
    public bool $discounting = false;

    /** In shekels, kept as text. */
    public string $discount = '';

    public string $discountReason = '';

    /** Set by the server when the weight is unusually large and needs a second look. */
    #[Locked]
    public bool $confirmingWeight = false;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::CreateSales->value);
    }

    public function mount(ShiftService $shifts): void
    {
        $this->requestToken = (string) Str::uuid();

        if (! $this->canTakeCash($shifts->openShiftOf(auth()->user()))) {
            $this->method = PaymentMethod::Transfer->value;
        }
    }

    /**
     * A quick weight button. Only the configured weights are accepted:
     * the value comes from the browser.
     */
    public function selectWeight(string $weight, SettingsService $settings): void
    {
        $weight = collect($settings->quickWeights())->first(fn (string $quick): bool => $quick === $weight);

        if ($weight === null) {
            return;
        }

        $this->quantity = $weight;
        $this->confirmingWeight = false;
        $this->resetValidation('quantity');
    }

    public function updatedQuantity(): void
    {
        $this->confirmingWeight = false;
    }

    /**
     * A changed discount clears the message about the old one; the live
     * quote under the field says at once what is wrong with the new one.
     */
    public function updatedDiscount(): void
    {
        $this->resetValidation('discount');
    }

    public function updatedInitiativeId(): void
    {
        $this->resetValidation();
        $this->reset('discounting', 'discount', 'discountReason', 'personId');
    }

    public function setReceived(string $note): void
    {
        if (in_array($note, self::NOTES, true)) {
            $this->received = $note;
        }
    }

    public function save(SaleService $sales, SettingsService $settings): void
    {
        // The unusual-weight question is open: only its own buttons answer it,
        // so pressing Enter (or حفظ) twice cannot skip the second look.
        if ($this->confirmingWeight) {
            return;
        }

        $this->normalizeInput();

        if ($this->isUnusualWeight($settings)) {
            $this->confirmingWeight = true;

            return;
        }

        $this->sell($sales);
    }

    /**
     * The cashier looked again and the large weight is right.
     */
    public function confirmWeight(SaleService $sales): void
    {
        if (! $this->confirmingWeight) {
            return;
        }

        $this->normalizeInput();
        $this->sell($sales);
    }

    public function cancelWeight(): void
    {
        $this->confirmingWeight = false;
    }

    public function render(SaleService $sales, ShiftService $shifts, SettingsService $settings, InitiativeBalanceService $balances): View
    {
        $shift = $shifts->openShiftOf(auth()->user());
        $priceError = null;
        $price = null;

        try {
            $price = $sales->priceOf($sales->productOnSale());
        } catch (ValidationException $exception) {
            $priceError = $exception->validator->errors()->first();
        }

        $initiative = $this->initiative();
        [$quote, $quoteError, $discountError] = $this->quote($sales, $initiative);
        $canDiscount = $this->initiativeId === '' && auth()->user()->can(Permission::GiveDiscount->value);
        $maxDiscountPercent = $canDiscount ? $sales->maxDiscountPercent(auth()->user()) : null;

        return view('livewire.sales.counter', [
            'canDiscount' => $canDiscount,
            'maxDiscountPercent' => $maxDiscountPercent,
            'maxDiscountAmount' => $quote !== null && $maxDiscountPercent !== null
                ? bcdiv(bcmul($quote['subtotal'], $maxDiscountPercent, 4), '100', 2)
                : null,
            'discountError' => $discountError,
            'shift' => $shift,
            'canTakeCash' => $this->canTakeCash($shift),
            'price' => $initiative !== null ? $initiative->subsidized_price : $price?->value,
            'initiatives' => $balances->onSale(),
            'personLimit' => $initiative?->per_person_limit_kg,
            'priceError' => $priceError,
            'quote' => $quote,
            'quoteError' => $quoteError,
            'change' => $quote !== null ? $this->change($quote['total']) : null,
            'quickWeights' => $settings->quickWeights(),
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
            'recentInvoices' => Invoice::query()
                ->with('payments.transferMethod')
                ->where('issued_by', auth()->id())
                ->latest('id')
                ->limit(self::RECENT_INVOICES)
                ->get(),
            'unusualWeight' => $settings->get(SettingKey::UnusualWeightKg),
        ]);
    }

    private function sell(SaleService $sales): void
    {
        $method = PaymentMethod::tryFrom($this->method) ?? PaymentMethod::Cash;
        $transferMethod = $method === PaymentMethod::Transfer && ctype_digit($this->transferMethodId)
            ? TransferMethod::query()->find((int) $this->transferMethodId)
            : null;

        try {
            $invoice = $sales->sellDirect(
                cashier: auth()->user(),
                requestToken: $this->requestToken,
                quantity: $this->quantity,
                method: $method,
                transferMethod: $transferMethod,
                reference: $method === PaymentMethod::Transfer ? $this->reference : null,
                discount: $this->discountInPlay(),
                discountReason: $this->discountInPlay() !== null ? $this->discountReason : null,
                initiative: $this->initiative(),
                personId: $this->personId,
            );
        } catch (ValidationException $exception) {
            $this->confirmingWeight = false;

            throw $this->onThisScreen($exception);
        }

        if ($invoice->wasRecentlyCreated) {
            $this->toast("فاتورة {$invoice->number}: ".Money::display($invoice->total).'.');
        } else {
            $this->toast("هذا البيع حُفظ من قبل في الفاتورة {$invoice->number}، ولم يتكرر.", ToastType::Info);
        }

        $this->startNextSale();

        // The view loads the printed invoice in a hidden frame, which prints itself.
        $this->dispatch('print-invoice', url: route('invoices.print', $invoice));
    }

    /**
     * Ready for the next customer: a new token, an empty weight, and cash
     * again (the usual way to pay) when cash can be taken.
     */
    private function startNextSale(): void
    {
        $this->requestToken = (string) Str::uuid();
        $this->reset('quantity', 'initiativeId', 'personId', 'reference', 'received', 'confirmingWeight', 'discounting', 'discount', 'discountReason');
        $this->resetValidation();

        if ($this->canTakeCash(app(ShiftService::class)->openShiftOf(auth()->user()))) {
            $this->method = PaymentMethod::Cash->value;
            $this->transferMethodId = '';
        }
    }

    /**
     * The service names its fields after its own arguments; put each
     * message under the field the cashier sees.
     */
    private function onThisScreen(ValidationException $exception): ValidationException
    {
        $fields = ['initiative' => 'initiativeId', 'transfer_method' => 'transferMethodId', 'allocations' => 'quantity', 'amount' => 'quantity', 'discount_reason' => 'discountReason'];

        return ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
            ->all());
    }

    /**
     * The quote for the weight (and discount) typed so far, or why there is
     * none: a problem with the weight, or with the discount. Nothing typed
     * yet is not an error.
     *
     * @return array{0: ?array{subtotal: string, discount: string, rounding: string, total: string}, 1: ?string, 2: ?string}
     */
    private function quote(SaleService $sales, ?Initiative $initiative): array
    {
        $quantity = Numbers::normalizeDigits(trim($this->quantity));

        if ($quantity === '') {
            return [null, null, null];
        }

        try {
            return [$sales->quote($quantity, discount: $this->discountInPlay() ?? '0.00', initiative: $initiative), null, null];
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            return isset($errors['discount'])
                ? [null, null, $errors['discount'][0]]
                : [null, $exception->validator->errors()->first(), null];
        }
    }

    /** A choice that is not an initiative fails: never a usual sale by surprise. */
    private function initiative(): ?Initiative
    {
        return $this->initiativeId === '' ? null : Initiative::query()->findOrFail($this->initiativeId);
    }

    /**
     * The discount typed, when the fields are open and it is not empty; the
     * screen sends no discount otherwise.
     */
    private function discountInPlay(): ?string
    {
        $discount = Numbers::normalizeDigits(trim($this->discount));

        return $this->discounting && $discount !== '' && $discount !== '0' ? $discount : null;
    }

    /**
     * What to hand back: received − total. Negative means the customer has
     * not given enough yet. Null when nothing valid was typed.
     */
    private function change(string $total): ?string
    {
        $received = Numbers::normalizeDigits(trim($this->received));

        if (preg_match('/^\d{1,6}(\.\d{1,2})?$/', $received) !== 1) {
            return null;
        }

        return bcsub($received, $total, 2);
    }

    private function isUnusualWeight(SettingsService $settings): bool
    {
        return preg_match('/^\d{1,3}(\.\d{1,3})?$/', $this->quantity) === 1
            && bccomp($this->quantity, $settings->get(SettingKey::UnusualWeightKg), 3) > 0;
    }

    /**
     * Cash goes into an open shift opened today; a shift left from an
     * earlier day has to be closed (cash counted) first.
     */
    private function canTakeCash(?Shift $shift): bool
    {
        return $shift !== null && ! $shift->isLeftOver();
    }

    /**
     * Phones with an Arabic keyboard type ١٫٥ and ٥٠٠١.
     */
    private function normalizeInput(): void
    {
        $this->quantity = Numbers::normalizeDigits(trim($this->quantity));
        $this->reference = trim($this->reference);
    }
}
