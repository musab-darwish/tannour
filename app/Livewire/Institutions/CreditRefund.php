<?php

namespace App\Livewire\Institutions;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Customer;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Services\PaymentService;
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
 * Giving an institution its free credit back (one that stopped ordering),
 * on its payment page: cash out of an open shift's drawer, or a transfer,
 * with a reason and a review. For whoever holds the sensitive permission.
 */
class CreditRefund extends Component
{
    use ShowsToasts;

    /** Only the server sets it. */
    #[Locked]
    public int $customerId;

    /** One per refund form: a double tap refunds once. */
    #[Locked]
    public string $requestToken = '';

    /** The form is open (it starts folded: refunding is the exception). */
    #[Locked]
    public bool $open = false;

    /** Checked, and showing what will happen. */
    #[Locked]
    public bool $reviewing = false;

    /** Shekels as typed, kept as text: never through a float. */
    public string $amount = '';

    /** cash or transfer. */
    public string $method = 'cash';

    public string $refundShiftId = '';

    public string $transferMethodId = '';

    public string $reference = '';

    public string $reason = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. The service checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::RefundCredit->value);
    }

    public function mount(Customer $customer): void
    {
        $this->customerId = $customer->id;
    }

    /** Open the form, the amount starting as all the free credit. */
    public function start(PaymentService $payments): void
    {
        $this->resetValidation();
        $this->reset('method', 'transferMethodId', 'reference', 'reason', 'reviewing');
        $this->amount = $payments->credit($this->institution())['free'];
        $this->refundShiftId = (string) ($this->openShifts()->firstWhere('user_id', auth()->id())->id ?? $this->openShifts()->first()->id ?? '');
        $this->requestToken = (string) Str::uuid();
        $this->open = true;
    }

    public function stop(): void
    {
        $this->resetValidation();
        $this->reset('open', 'reviewing');
    }

    /** Check the form, then say exactly what will happen. */
    public function review(PaymentService $payments): void
    {
        $this->resetValidation();
        $this->amount = Numbers::normalizeDigits(trim($this->amount));

        $this->asFields(function () use ($payments): void {
            $payments->ensureValidAmount($this->amount);
            $method = $payments->checkMethod($this->method, $this->transferMethod(), $this->reference);

            if (bccomp($this->amount, $payments->credit($this->institution())['free'], 2) > 0) {
                throw ValidationException::withMessages(['amount' => 'المبلغ أكثر من الرصيد الحر.']);
            }

            if ($method === PaymentMethod::Cash && $this->shift() === null) {
                throw ValidationException::withMessages(['refund_shift' => 'اختر الوردية التي يخرج النقد من درجها.']);
            }

            if (mb_strlen(trim($this->reason)) < 5 || mb_strlen(trim($this->reason)) > 500) {
                throw ValidationException::withMessages(['reason' => 'اكتب سبب الرد (من 5 أحرف حتى 500).']);
            }
        });

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    public function refund(PaymentService $payments): void
    {
        if (! $this->reviewing) {
            return;
        }

        try {
            $this->asFields(function () use ($payments): void {
                $method = $payments->checkMethod($this->method, $this->transferMethod(), $this->reference);
                $transfer = $method === PaymentMethod::Transfer;
                $institution = $this->institution();

                $refund = $payments->refundCredit(
                    auth()->user(),
                    $institution,
                    $this->amount,
                    $method,
                    $transfer ? null : $this->shift(),
                    $transfer ? $this->transferMethod() : null,
                    $transfer ? $this->reference : null,
                    $this->reason,
                    $this->requestToken,
                );

                $this->toast('رُدّ '.Money::display($refund->amount)." من رصيد {$institution->name}".($transfer ? ' بالتحويل.' : ' نقداً.'));
            });
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        $this->reset('open', 'reviewing', 'amount', 'reason', 'reference', 'transferMethodId');
        $this->dispatch('credit-refunded');
    }

    public function render(PaymentService $payments): View
    {
        return view('livewire.institutions.credit-refund', [
            'institution' => $this->institution(),
            'credit' => $payments->credit($this->institution()),
            'openShifts' => $this->open ? $this->openShifts() : collect(),
            'transferMethods' => $this->open ? TransferMethod::query()->active()->orderBy('name')->get() : collect(),
            'chosenShift' => $this->reviewing ? $this->shift() : null,
            'chosenTransferMethod' => $this->reviewing ? $this->transferMethod() : null,
        ]);
    }

    private function institution(): Customer
    {
        return Customer::query()->findOrFail($this->customerId);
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

    private function shift(): ?Shift
    {
        return ctype_digit($this->refundShiftId) ? Shift::query()->usable()->with('user')->find((int) $this->refundShiftId) : null;
    }

    private function transferMethod(): ?TransferMethod
    {
        return ctype_digit($this->transferMethodId) ? TransferMethod::query()->active()->find((int) $this->transferMethodId) : null;
    }

    /**
     * Run a check or the service, and put any refusal under the field it is about.
     *
     * @param  callable(): void  $action
     */
    private function asFields(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $fields = ['transfer_method' => 'transferMethodId', 'reference' => 'reference', 'method' => 'method', 'refund_shift' => 'refundShiftId', 'reason' => 'reason'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'amount' => $messages])
                ->all());
        }
    }
}
