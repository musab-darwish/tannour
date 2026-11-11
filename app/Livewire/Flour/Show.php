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

    public function mount(FlourDeposit $deposit, ShiftService $shifts): void
    {
        $this->depositId = $deposit->id;
        $this->requestToken = (string) Str::uuid();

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
    }

    public function render(FlourService $flour, ShiftService $shifts): View
    {
        $deposit = $this->deposit()->load(['customer', 'receivedBy', 'inspectedBy', 'invoice']);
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
