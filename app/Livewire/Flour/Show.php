<?php

namespace App\Livewire\Flour;

use App\Enums\FlourDepositStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\FlourDeposit;
use App\Models\TransferMethod;
use App\Services\FlourService;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One deposit, and the step it is waiting for: inspection (for whoever
 * inspects), payment (for whoever receives flour), or nothing more to do.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $depositId;

    /** One payment request per page load, as on the sale screen. */
    #[Locked]
    public string $requestToken = '';

    public bool $rejecting = false;

    public string $rejectionReason = '';

    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

    /** Bread to hand out, in kilos, kept as text. */
    public string $breadKg = '';

    /** One per withdrawal, renewed after each: a double click hands out bread once. */
    #[Locked]
    public string $withdrawToken = '';

    /** Showing "this much to this customer, this much left" before handing out. */
    #[Locked]
    public bool $reviewingWithdrawal = false;

    /** The withdrawal being corrected. Only the server sets it, after checking it belongs here. */
    #[Locked]
    public ?int $correctingId = null;

    public string $correctionKg = '';

    public string $correctionReason = '';

    /** The cancel form is open (an unpaid deposit only). */
    public bool $cancelling = false;

    public string $cancelReason = '';

    public function mount(FlourDeposit $deposit, ShiftService $shifts): void
    {
        $this->depositId = $deposit->id;
        $this->requestToken = (string) Str::uuid();
        $this->withdrawToken = (string) Str::uuid();

        $shift = $shifts->openShiftOf(auth()->user());

        if ($shift === null || $shift->isLeftOver()) {
            $this->method = PaymentMethod::Transfer->value;
        }
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->deposit());
    }

    public function accept(FlourService $flour): void
    {
        $flour->inspect($this->deposit(), auth()->user(), true);

        $this->toast('قُبل الطحين. بانتظار دفع الأجرة.');
    }

    public function reject(FlourService $flour): void
    {
        $this->resetValidation('rejectionReason');

        try {
            $flour->inspect($this->deposit(), auth()->user(), false, $this->rejectionReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['rejectionReason' => $exception->validator->errors()->first()]);
        }

        $this->reset('rejecting', 'rejectionReason');
        $this->toast('رُفض الطحين، ويُعاد للزبون.', ToastType::Warning);
    }

    public function pay(FlourService $flour): void
    {
        $method = PaymentMethod::tryFrom($this->method) ?? PaymentMethod::Cash;

        try {
            $deposit = $flour->pay(
                $this->deposit(),
                auth()->user(),
                $this->requestToken,
                $method,
                $method === PaymentMethod::Transfer && ctype_digit($this->transferMethodId) ? TransferMethod::query()->find((int) $this->transferMethodId) : null,
                $method === PaymentMethod::Transfer ? $this->reference : null,
            );
        } catch (ValidationException $exception) {
            $fields = ['transfer_method' => 'transferMethodId', 'price' => 'method', 'deposit' => 'method', 'request' => 'method'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $this->toast('دُفعت الأجرة '.Money::display($deposit->fee_total).'، ورصيد الخبز '.Numbers::trimDecimal($deposit->bread_kg_remaining).' كغ.');

        // The fee's invoice is also the customer's flour receipt: print it.
        $this->dispatch('print-document', url: route('invoices.print', $deposit->invoice_id));
    }

    /** The whole balance, in one tap. */
    public function takeAll(): void
    {
        $deposit = $this->deposit();

        if ($deposit->isActive()) {
            $this->breadKg = Numbers::trimDecimal($deposit->bread_kg_remaining);
            $this->reviewingWithdrawal = false;
        }
    }

    public function updatedBreadKg(): void
    {
        $this->reviewingWithdrawal = false;
    }

    /**
     * Step one: check the weight against the balance, then show who gets
     * what and what is left, so the cashier can check it is the right
     * customer before handing out bread.
     */
    public function reviewWithdrawal(): void
    {
        $this->breadKg = Numbers::normalizeDigits(trim($this->breadKg));
        $deposit = $this->deposit();

        $this->validate(['breadKg' => ['required', 'regex:/^\d{1,4}(\.\d{1,3})?$/', 'numeric', 'gt:0']], attributes: ['breadKg' => 'وزن الخبز']);

        if ($deposit->isActive() && bccomp($this->breadKg, $deposit->bread_kg_remaining, 3) > 0) {
            throw ValidationException::withMessages(['breadKg' => 'الرصيد '.Numbers::trimDecimal($deposit->bread_kg_remaining).' كغ فقط.']);
        }

        $this->reviewingWithdrawal = true;
    }

    public function backToWithdrawal(): void
    {
        $this->reviewingWithdrawal = false;
    }

    /**
     * Step two: hand it out. The service checks everything again.
     */
    public function withdraw(FlourService $flour): void
    {
        if (! $this->reviewingWithdrawal) {
            return;
        }

        try {
            $withdrawal = $flour->withdraw($this->deposit(), auth()->user(), $this->breadKg, $this->withdrawToken);
        } catch (ValidationException $exception) {
            $this->reviewingWithdrawal = false;

            throw ValidationException::withMessages(['breadKg' => $exception->validator->errors()->first()]);
        }

        $deposit = $this->deposit();
        $this->reset('breadKg', 'reviewingWithdrawal');
        $this->withdrawToken = (string) Str::uuid();

        $this->toast($deposit->isActive()
            ? 'سُلّم '.Numbers::trimDecimal($withdrawal->bread_kg).' كغ. الرصيد المتبقي '.Numbers::trimDecimal($deposit->bread_kg_remaining).' كغ.'
            : 'سُلّم '.Numbers::trimDecimal($withdrawal->bread_kg).' كغ، وانتهى الرصيد. أُغلق الإيصال.');

        $this->dispatch('print-document', url: route('flour.withdrawals.print', $withdrawal));
    }

    public function startCorrecting(int $withdrawalId): void
    {
        Gate::authorize(Permission::CorrectFlourWithdrawals->value);

        $withdrawal = $this->deposit()->withdrawals()->whereDoesntHave('reversal')->find($withdrawalId);

        if ($withdrawal !== null) {
            $this->correctingId = $withdrawal->id;
            $this->correctionKg = Numbers::trimDecimal($withdrawal->bread_kg);
            $this->correctionReason = '';
            $this->resetValidation();
        }
    }

    public function stopCorrecting(): void
    {
        $this->reset('correctingId', 'correctionKg', 'correctionReason');
        $this->resetValidation();
    }

    /**
     * Give back the bread a wrong withdrawal took (all of it, or part).
     */
    public function correct(FlourService $flour): void
    {
        if ($this->correctingId === null) {
            return;
        }

        $withdrawal = $this->deposit()->withdrawals()->findOrFail($this->correctingId);
        $this->correctionKg = Numbers::normalizeDigits(trim($this->correctionKg));

        try {
            $reversal = $flour->correctWithdrawal($withdrawal, auth()->user(), $this->correctionKg, $this->correctionReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$field === 'reason' ? 'correctionReason' : 'correctionKg' => $messages])
                ->all());
        }

        $this->stopCorrecting();
        $this->toast('أُعيد '.Numbers::trimDecimal($reversal->bread_kg).' كغ إلى الرصيد. الرصيد الآن '.Numbers::trimDecimal($this->deposit()->bread_kg_remaining).' كغ.');
    }

    /**
     * Cancel a deposit nobody paid for. A paid one is cancelled with its
     * invoice, on the invoice's page, where the fee is given back.
     */
    public function cancelDeposit(FlourService $flour): void
    {
        $this->resetValidation('cancelReason');

        try {
            $deposit = $flour->cancel($this->deposit(), auth()->user(), $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->reset('cancelling', 'cancelReason');
        $this->toast("أُلغي الإيصال {$deposit->receipt_number}. يُعاد الطحين للزبون.", ToastType::Warning);
    }

    public function render(FlourService $flour, ShiftService $shifts): View
    {
        $deposit = $this->deposit()->load(['customer', 'receivedBy', 'inspectedBy', 'cancelledBy', 'invoice', 'withdrawals' => fn ($query) => $query->with(['user', 'reversal.user'])->latest('id')]);
        $user = auth()->user();
        $quote = null;
        $quoteError = null;

        if ($deposit->status === FlourDepositStatus::Accepted) {
            try {
                $quote = $flour->quote($deposit);
            } catch (ValidationException $exception) {
                $quoteError = $exception->validator->errors()->first();
            }
        }

        $shift = $shifts->openShiftOf($user);

        return view('livewire.flour.show', [
            'deposit' => $deposit,
            'canInspect' => $deposit->status === FlourDepositStatus::Pending && $user->can(Permission::InspectFlour->value),
            'canPay' => $deposit->status === FlourDepositStatus::Accepted && $user->can(Permission::ManageFlourDeposits->value),
            'canWithdraw' => $deposit->isActive() && $user->can(Permission::ManageFlourDeposits->value),
            'canCancel' => $deposit->isUnpaid() && $user->can(Permission::ManageFlourDeposits->value),
            // Checked here, not only in the policy: the owner passes every check.
            'canCancelPaid' => $deposit->isUntouched() && ! $deposit->invoice->isCancelled() && Gate::allows('cancel', $deposit->invoice),
            'canCorrect' => in_array($deposit->status, [FlourDepositStatus::Active, FlourDepositStatus::Closed], true)
                && $user->can(Permission::CorrectFlourWithdrawals->value),
            'remainingAfter' => $this->reviewingWithdrawal && $deposit->isActive() && preg_match('/^\d{1,4}(\.\d{1,3})?$/', $this->breadKg) === 1
                ? bcsub($deposit->bread_kg_remaining, $this->breadKg, 3)
                : null,
            'canTakeCash' => $shift !== null && ! $shift->isLeftOver(),
            'quote' => $quote,
            'quoteError' => $quoteError,
            'exceedsBags' => $flour->exceedsBags($deposit->flour_kg, $deposit->bags_count),
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
        ])->title("إيصال طحين {$deposit->receipt_number}");
    }

    private function deposit(): FlourDeposit
    {
        return FlourDeposit::query()->findOrFail($this->depositId);
    }
}
