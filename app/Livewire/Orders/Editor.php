<?php

namespace App\Livewire\Orders;

use App\Enums\CustomerType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SettingsService;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * One screen to take an institution's order and to change or cancel it
 * while it is open. Choosing the institution shows what it already owes,
 * how much of that is overdue, and its debt limit if it has one. The price
 * starts as the bread's current selling price, to be agreed.
 *
 * A delivered or cancelled order opens read-only.
 */
class Editor extends Component
{
    use ShowsToasts;

    /** The order being changed (null for a new one). Only the server sets it. */
    #[Locked]
    public ?int $orderId = null;

    /** The chosen institution. Only the server sets it, from a search result. */
    #[Locked]
    public ?int $customerId = null;

    /** One per page load: a double tap takes the order once. */
    #[Locked]
    public string $requestToken = '';

    public string $customerSearch = '';

    public string $productId = '';

    /** As the datetime-local field sends it: 2026-11-19T07:00. */
    public string $deliverAt = '';

    /** Kilos and shekels, kept as text: never through a float. */
    public string $weightKg = '';

    public string $unitPrice = '';

    public string $notes = '';

    /** Who took the bread of an instant delivery, when known. */
    public string $recipientName = '';

    public string $cancelReason = '';

    /** Reviewing an instant delivery: the form is set aside until confirmed or taken back. */
    #[Locked]
    public bool $reviewingNow = false;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. OrderService checks it again.
     */
    public function boot(): void
    {
        Gate::authorize('manage', Order::class);
    }

    public function mount(OrderService $orders, ?Order $order = null): void
    {
        if ($order?->exists) {
            $this->orderId = $order->id;
            $this->customerId = $order->customer_id;
            $this->productId = (string) $order->product_id;
            $this->deliverAt = $order->deliver_at->format('Y-m-d\TH:i');
            $this->weightKg = Numbers::trimDecimal($order->weight_kg);
            $this->unitPrice = $order->unit_price;
            $this->notes = $order->notes ?? '';

            return;
        }

        $bread = Product::query()->active()->orderBy('id')->first();
        $this->productId = (string) ($bread->id ?? '');
        $this->deliverAt = now()->addDay()->setTime(7, 0)->format('Y-m-d\TH:i');
        $this->unitPrice = $bread !== null ? ($orders->suggestedPrice($bread) ?? '') : '';
        $this->requestToken = (string) Str::uuid();
    }

    /** A search result: an active institution, and only while taking a new order. */
    public function chooseCustomer(int $id): void
    {
        if ($this->orderId !== null) {
            return;
        }

        $institution = Customer::query()->active()->where('type', CustomerType::Institution)->find($id);

        if ($institution !== null) {
            $this->customerId = $institution->id;
            $this->reset('customerSearch');
            $this->resetValidation('customer');
        }
    }

    /**
     * Fill the form like the institution's latest order: the same bread,
     * weight, agreed price, notes and hour. On the day already chosen, or
     * the day after that order if it is later, so copying tomorrow's order
     * takes the day after. Only while taking a new order; the order copied
     * is found here, never named by the browser.
     */
    public function copyPrevious(OrderService $orders): void
    {
        $institution = $this->orderId === null && $this->customerId !== null ? Customer::query()->find($this->customerId) : null;
        $previous = $institution !== null ? $orders->previousOrder($institution) : null;

        if ($previous === null) {
            return;
        }

        $typedDay = substr(Numbers::normalizeDigits(trim($this->deliverAt)), 0, 10);
        $chosen = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $typedDay) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $typedDay, config('app.timezone')) : null)
            ?: CarbonImmutable::now()->addDay()->startOfDay();
        $dayAfter = $previous->deliver_at->toImmutable()->addDay()->startOfDay();
        $day = $dayAfter->gt($chosen) ? $dayAfter : $chosen;

        $this->deliverAt = $day->format('Y-m-d').'T'.$previous->deliver_at->format('H:i');
        $this->weightKg = Numbers::trimDecimal($previous->weight_kg);
        $this->unitPrice = $previous->unit_price;
        $this->notes = $previous->notes ?? '';

        if ($previous->product->is_active) {
            $this->productId = (string) $previous->product_id;
        }

        $this->resetValidation();
    }

    public function changeCustomer(): void
    {
        if ($this->orderId === null) {
            $this->customerId = null;
        }
    }

    public function save(OrderService $orders): void
    {
        $this->resetValidation();

        $this->showingErrors(function () use ($orders): void {
            if ($this->orderId !== null) {
                $order = $orders->update(auth()->user(), $this->order(), $this->deliverAt, $this->weightKg, $this->unitPrice, $this->notes);
                $this->toastAfterRedirect("حُفظ تعديل الطلب #{$order->id}.");

                return;
            }

            $institution = $this->chosenInstitution();
            $order = $orders->create(auth()->user(), $institution, $this->chosenProduct(), $this->deliverAt, $this->weightKg, $this->unitPrice, $this->notes, $this->requestToken);
            $this->toastAfterRedirect("سُجّل الطلب #{$order->id} لـ{$institution->name}.");
        });

        $this->redirectRoute('orders.index', navigate: true);
    }

    /**
     * The institution takes its bread now: check what was typed, then show
     * what the invoice will say before issuing it. Only for a new order.
     */
    public function reviewNow(OrderService $orders): void
    {
        if ($this->orderId !== null) {
            return;
        }

        $this->resetValidation();

        $this->showingErrors(function () use ($orders): void {
            $institution = $this->chosenInstitution();
            $this->chosenProduct();
            $orders->deliveryFigures($this->weightKg, $this->unitPrice);
            $orders->ensureWithinCreditLimit($institution, (string) $this->estimate());
        });

        $this->reviewingNow = true;
    }

    public function backToForm(): void
    {
        $this->reviewingNow = false;
    }

    /** The order and its invoice at once, then the invoice, to be printed. */
    public function deliverNow(OrderService $orders): void
    {
        if ($this->orderId !== null || ! $this->reviewingNow) {
            return;
        }

        try {
            $this->showingErrors(function () use ($orders): void {
                $institution = $this->chosenInstitution();
                $invoice = $orders->deliverNow(auth()->user(), $institution, $this->chosenProduct(), $this->weightKg, $this->unitPrice, $this->notes, $this->requestToken, $this->recipientName);

                $this->toastAfterRedirect("سُلِّم الخبز لـ{$institution->name}، وصدرت الفاتورة {$invoice->number}.");
                $this->redirectRoute('invoices.show', $invoice, navigate: true);
            });
        } catch (ValidationException $exception) {
            // The name is typed while reviewing: stay there to correct it.
            $this->reviewingNow = array_key_exists('recipientName', $exception->errors());

            throw $exception;
        }
    }

    /**
     * The order will not happen: it stays, with who cancelled it and why.
     */
    public function cancel(OrderService $orders): void
    {
        if ($this->orderId === null) {
            return;
        }

        $this->resetValidation('cancelReason');

        try {
            $order = $orders->cancel(auth()->user(), $this->order(), $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->toastAfterRedirect("أُلغي الطلب #{$order->id}.", ToastType::Warning);
        $this->redirectRoute('orders.index', navigate: true);
    }

    /** A payment ahead was recorded below: render again, so the institution's credit shows it. */
    #[On('advance-recorded')]
    public function refreshCredit(): void {}

    public function render(OrderService $orders, PaymentService $payments): View
    {
        $order = $this->orderId !== null
            ? Order::query()->with(['customer', 'product', 'createdBy', 'cancelledBy', 'deliveredBy', 'invoice.items', 'invoices' => fn ($invoices) => $invoices->where('status', InvoiceStatus::Cancelled)->with('cancelledBy')->orderBy('id')])->find($this->orderId)
            : null;
        $institution = $this->customerId !== null ? Customer::query()->find($this->customerId) : null;
        $previous = $order === null && $institution !== null ? $orders->previousOrder($institution) : null;

        return view('livewire.orders.editor', [
            'order' => $order,
            'editable' => $order === null || $order->status->isOpen(),
            'institution' => $institution,
            'debt' => $institution !== null ? $orders->institutionDebt($institution) : null,
            // Without this order: the room is what this order may come to.
            'creditUse' => $institution?->credit_limit !== null ? $orders->creditUse($institution, $order) : null,
            'matches' => $this->matches(),
            'products' => Product::query()->active()->orderBy('id')->get(),
            'estimate' => $this->estimate(),
            'previous' => $previous,
            'previousPriceNow' => $previous !== null ? $orders->suggestedPrice($previous->product) : null,
            // Another order of the institution for the same working day: maybe the same one twice.
            'sameDay' => $institution !== null && ($order === null || $order->status->isOpen())
                ? $orders->openOrdersOn($institution, $this->deliverAt, $order)
                : collect(),
            'now' => $now = $this->instantReview($orders, $institution),
            'noTransferAccounts' => $now !== null && app(SettingsService::class)->institutionIssuerSnapshot()['transfer_accounts'] === [],
            'dueDate' => $institution !== null ? today()->addDays($institution->paymentTermsDays()) : null,
            'credit' => $credit = $institution !== null ? $payments->credit($institution) : null,
            'creditParts' => $credit !== null ? $this->creditParts($credit, $order !== null ? $payments->reservedFor($order) : '0.00', $order) : [],
            // What was paid ahead for this order and not rejected: it stays credit if the order is cancelled.
            'paidAhead' => $order !== null
                ? $orders->advances($order)->reject(fn (Payment $payment): bool => $payment->status === PaymentStatus::Rejected)
                    ->reduce(fn (string $sum, Payment $payment): string => bcadd($sum, $payment->amount, 2), '0.00')
                : '0.00',
        ])->title($order !== null ? "الطلب #{$order->id}" : 'طلب مؤسسة جديد');
    }

    /**
     * The institution's credit as it will be used, when part of it is kept
     * for orders still to be delivered: paid ahead for this order, kept for
     * its other orders, and the rest, taken off its next invoice. Each part
     * with how it reads after the one before it; one part alone is all of it.
     *
     * @param  array{available: string, reserved: string, free: string, pending: string}  $credit
     * @param  string  $forThis  of the reserved part, what is kept for this order
     * @return list<array{lead: string, amount: ?string, what: string}>
     */
    private function creditParts(array $credit, string $forThis, ?Order $order): array
    {
        if (bccomp($credit['reserved'], '0', 2) <= 0) {
            return [];
        }

        $parts = array_values(array_filter([
            ['amount' => $forThis, 'what' => 'مدفوع مقدماً لهذا الطلب'],
            ['amount' => bcsub($credit['reserved'], $forThis, 2), 'what' => $order === null ? 'محجوز لطلبات لم تُسلَّم' : 'محجوز لطلبات أخرى لم تُسلَّم'],
            ['amount' => $credit['free'], 'what' => 'يُخصم من فاتورتها القادمة', 'free' => true],
        ], fn (array $part): bool => bccomp($part['amount'], '0', 2) > 0));

        if (count($parts) === 1) {
            return [['lead' => 'كله', 'amount' => null, 'what' => $parts[0]['what']]];
        }

        return array_map(fn (array $part, int $index): array => [
            'lead' => match (true) {
                $index === 0 => 'منها',
                isset($part['free']) => 'والباقي',
                default => 'ومنها',
            },
            'amount' => $part['amount'],
            'what' => $part['what'],
        ], $parts, array_keys($parts));
    }

    private function order(): Order
    {
        return Order::query()->findOrFail($this->orderId);
    }

    private function chosenInstitution(): Customer
    {
        return ($this->customerId !== null ? Customer::query()->find($this->customerId) : null)
            ?? throw ValidationException::withMessages(['customer' => 'اختر المؤسسة.']);
    }

    private function chosenProduct(): Product
    {
        return (ctype_digit($this->productId) ? Product::query()->find((int) $this->productId) : null)
            ?? throw ValidationException::withMessages(['product' => 'اختر الخبز.']);
    }

    /**
     * What the invoice of an instant delivery will say, while reviewing it.
     *
     * @return array{weight: string, total: string}|null
     */
    private function instantReview(OrderService $orders, ?Customer $institution): ?array
    {
        if (! $this->reviewingNow || $institution === null) {
            return null;
        }

        try {
            return $orders->deliveryFigures($this->weightKg, $this->unitPrice);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return Collection<int, Customer>
     */
    private function matches(): Collection
    {
        if ($this->customerId !== null || mb_strlen(trim($this->customerSearch)) < 2) {
            return collect();
        }

        return Customer::query()->active()->where('type', CustomerType::Institution)->search($this->customerSearch)->orderBy('name')->limit(6)->get();
    }

    /** Weight × price as typed, while typing; null until both are numbers. */
    private function estimate(): ?string
    {
        $weight = Numbers::normalizeDigits(trim($this->weightKg));
        $price = Numbers::normalizeDigits(trim($this->unitPrice));

        if (preg_match('/^\d{1,4}(\.\d{1,3})?$/', $weight) !== 1 || preg_match('/^\d{1,4}(\.\d{1,2})?$/', $price) !== 1) {
            return null;
        }

        return bcround(bcmul($weight, $price, 5), 2);
    }

    /**
     * Run a service call and put any refusal under the field it is about.
     *
     * @param  callable(): void  $action
     */
    private function showingErrors(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $fields = [
                'deliver_at' => 'deliverAt',
                'weight_kg' => 'weightKg',
                'unit_price' => 'unitPrice',
                'product' => 'productId',
                'request' => 'deliverAt',
                'status' => 'deliverAt',
                // Past the debt limit: said where the order is typed, since a smaller one may fit.
                'credit_limit' => 'weightKg',
                'recipient_name' => 'recipientName',
            ];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }
    }
}
