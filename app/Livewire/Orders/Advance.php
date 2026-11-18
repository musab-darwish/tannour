<?php

namespace App\Livewire\Orders;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Order;
use App\Models\TransferMethod;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Payments made ahead for an open order, on the order's screen: what was
 * paid so far, and a form to take another (cash into the receiver's
 * drawer, or a transfer), with a review before it is recorded. The money
 * is taken off the order's invoice on delivery; if the order is
 * cancelled, it stays the institution's credit.
 */
class Advance extends Component
{
    use ShowsToasts;

    /** Only the server sets it. */
    #[Locked]
    public int $orderId;

    /** One per payment form: a double tap records it once. */
    #[Locked]
    public string $requestToken = '';

    /** Checked, and showing what will be recorded. */
    #[Locked]
    public bool $reviewing = false;

    /** Shekels as typed, kept as text: never through a float. */
    public string $amount = '';

    /** cash or transfer. */
    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. The service checks recording again.
     */
    public function boot(): void
    {
        Gate::authorize('manage', Order::class);
    }

    public function mount(Order $order): void
    {
        $this->orderId = $order->id;
        $this->requestToken = (string) Str::uuid();
    }

    /** Check the form, then say exactly what will be recorded. */
    public function review(PaymentService $payments): void
    {
        Gate::authorize(Permission::RecordPayments->value);

        $this->resetValidation();
        $this->amount = Numbers::normalizeDigits(trim($this->amount));

        $this->asFields(function () use ($payments): void {
            $payments->ensureValidAmount($this->amount);

            if ($this->method === PaymentMethod::Transfer->value) {
                $transferMethod = $this->transferMethod() ?? throw ValidationException::withMessages(['transfer_method' => 'اختر تطبيق التحويل.']);

                if (trim($this->reference) === '') {
                    throw ValidationException::withMessages(['reference' => 'اكتب رقم الحوالة.']);
                }

                if ($payments->paymentWithReference($transferMethod, $this->reference) !== null) {
                    throw ValidationException::withMessages(['reference' => 'رقم الحوالة مستخدم.']);
                }
            } elseif ($this->method !== PaymentMethod::Cash->value) {
                throw ValidationException::withMessages(['method' => 'اختر نقداً أو تحويلاً.']);
            }
        });

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    public function record(OrderService $orders): void
    {
        if (! $this->reviewing) {
            return;
        }

        $method = PaymentMethod::from($this->method === PaymentMethod::Transfer->value ? 'transfer' : 'cash');

        try {
            $this->asFields(function () use ($orders, $method): void {
                $payment = $orders->receiveAdvance(
                    auth()->user(),
                    Order::query()->findOrFail($this->orderId),
                    $this->amount,
                    $method,
                    $method === PaymentMethod::Transfer ? $this->transferMethod() : null,
                    $method === PaymentMethod::Transfer ? $this->reference : null,
                    $this->requestToken,
                );

                $this->toast('سُجّلت دفعة مقدمة '.Money::display($payment->amount)
                    .($payment->status === PaymentStatus::Pending ? '، بانتظار تأكيد وصول الحوالة.' : '. تُخصم من فاتورة الطلب عند التسليم.'));
            });
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        // Ready for another payment, with a fresh token.
        $this->reset('amount', 'transferMethodId', 'reference', 'reviewing');
        $this->method = PaymentMethod::Cash->value;
        $this->requestToken = (string) Str::uuid();
        $this->dispatch('advance-recorded');
    }

    public function render(OrderService $orders): View
    {
        $order = Order::query()->findOrFail($this->orderId);

        return view('livewire.orders.advance', [
            'order' => $order,
            'advances' => $orders->advances($order),
            'canRecord' => $order->status->isOpen() && Gate::allows(Permission::RecordPayments->value),
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
            'chosenTransferMethod' => $this->reviewing ? $this->transferMethod() : null,
        ]);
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
            $fields = ['transfer_method' => 'transferMethodId', 'reference' => 'reference', 'method' => 'method'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'amount' => $messages])
                ->all());
        }
    }
}
