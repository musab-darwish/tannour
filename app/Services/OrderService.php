<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SequenceName;
use App\Enums\SettingKey;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * An institution's orders, before delivery: taking one, changing what was
 * agreed, moving it through the bakery, and cancelling it.
 *
 * Whoever handles institution invoices (the cashier) takes, changes,
 * cancels and delivers orders, delivering being what issues the invoice,
 * and whoever records payments takes a payment ahead for one;
 * whoever updates order statuses (the production manager) moves them
 * between new, preparing and ready.
 *
 * Lock order, as everywhere: the order before its invoice; on delivery,
 * then the institution, its payments and its invoices (applyCredit()).
 * Taking or changing an order locks the institution too, after the order,
 * so two orders taken at once cannot both fit under its debt limit.
 *
 * The debt limit holds on taking an order, and on changing one to more:
 * an order already taken is delivered whatever it comes to, since its
 * bread is baked.
 *
 * The request token works as in a sale: the same request twice takes the
 * order once.
 */
class OrderService
{
    public const string MAX_KG = '9999.999';

    public const string MAX_PRICE = '9999.99';

    public function __construct(
        private readonly PriceService $prices,
        private readonly CauserResolver $causer,
        private readonly SequenceService $sequences,
        private readonly SettingsService $settings,
        private readonly PaymentService $payments,
    ) {}

    /**
     * The price to start from: the bread's current selling price. The order
     * keeps what was agreed, whatever the selling price does later.
     */
    public function suggestedPrice(Product $product): ?string
    {
        return $this->prices->current(PriceType::BreadPerKg, $product)?->value;
    }

    /**
     * An institution's latest order that was not cancelled: a shelter
     * ordering the same bread every day takes the next one like it.
     */
    public function previousOrder(Customer $institution): ?Order
    {
        return Order::query()
            ->with('product')
            ->where('customer_id', $institution->id)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->latest('deliver_at')
            ->latest('id')
            ->first();
    }

    /**
     * The institution's open orders for the working day of a delivery time
     * as typed, besides the one being edited: the same order taken twice
     * is easy to miss once an order can be copied in one tap. Nothing for
     * a time that does not read.
     *
     * @return EloquentCollection<int, Order>
     */
    public function openOrdersOn(Customer $institution, string $deliverAt, ?Order $except = null): EloquentCollection
    {
        try {
            $day = WorkDay::of($this->deliveryTime($deliverAt));
        } catch (ValidationException) {
            return new EloquentCollection;
        }

        return Order::query()
            ->where('customer_id', $institution->id)
            ->whereIn('status', OrderStatus::open())
            ->where('deliver_at', '>=', WorkDay::start($day))
            ->where('deliver_at', '<', WorkDay::end($day))
            ->when($except !== null, fn ($orders) => $orders->whereKeyNot($except?->id))
            ->orderBy('deliver_at')
            ->get();
    }

    /**
     * What an institution owes now, and how much of it is past its due date:
     * shown while taking its order. Only confirmed payments count, as on
     * the invoice itself.
     *
     * @return array{owed: string, overdue: string, overdue_invoices: int}
     */
    public function institutionDebt(Customer $institution): array
    {
        $open = Invoice::query()
            ->where('customer_id', $institution->id)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid]);

        $remaining = fn ($query): string => bcsub(
            bcadd((string) (clone $query)->sum('total'), '0', 2),
            bcadd((string) (clone $query)->sum('paid'), '0', 2),
            2,
        );
        $overdue = (clone $open)->whereDate('due_date', '<', today());

        return [
            'owed' => $remaining($open),
            'overdue' => $remaining($overdue),
            'overdue_invoices' => (clone $overdue)->count(),
        ];
    }

    /**
     * How near an institution is to its debt limit. What counts towards it:
     * what it owes on its invoices, with its open orders at their agreed
     * price, less the confirmed money it has paid ahead or beyond its
     * invoices. A transfer waiting to be confirmed does not count yet, as
     * everywhere. "Used" may be below zero: credit beyond everything owed
     * leaves room above the limit itself.
     *
     * @return array{limit: ?string, used: string, room: ?string}
     */
    public function creditUse(Customer $institution, ?Order $except = null): array
    {
        $openOrders = Order::query()
            ->where('customer_id', $institution->id)
            ->whereIn('status', OrderStatus::open())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->get(['weight_kg', 'unit_price'])
            ->reduce(fn (string $sum, Order $order): string => bcadd($sum, $order->estimatedTotal(), 2), '0.00');

        $used = bcsub(
            bcadd($this->institutionDebt($institution)['owed'], $openOrders, 2),
            $this->payments->credit($institution)['available'],
            2,
        );
        $limit = $institution->credit_limit;

        return [
            'limit' => $limit,
            'used' => $used,
            'room' => match (true) {
                $limit === null => null,
                bccomp($limit, $used, 2) > 0 => bcsub($limit, $used, 2),
                default => '0.00',
            },
        ];
    }

    /**
     * Refuse an order that would take the institution past its debt limit.
     * Public for the instant delivery's review; create() checks it again,
     * with the institution locked.
     */
    public function ensureWithinCreditLimit(Customer $institution, string $orderTotal, ?Order $except = null): void
    {
        if ($institution->credit_limit === null) {
            return;
        }

        ['used' => $used, 'room' => $room] = $this->creditUse($institution, $except);

        if (bccomp(bcadd($used, $orderTotal, 2), $institution->credit_limit, 2) <= 0) {
            return;
        }

        $owes = Money::display(bccomp($used, '0', 2) > 0 ? $used : '0.00');
        $limit = Money::display($institution->credit_limit);

        throw ValidationException::withMessages(['credit_limit' => bccomp((string) $room, '0', 2) > 0
            ? "حد دين {$institution->name} {$limit}، وعليها مع طلباتها المفتوحة {$owes}، فلا يتسع إلا لطلب بـ ".Money::display((string) $room).'. خفّف الطلب، أو اطلب منها دفعة.'
            : "بلغت {$institution->name} حد دينها ({$limit}): عليها مع طلباتها المفتوحة {$owes}. اطلب منها دفعة قبل طلب جديد.",
        ]);
    }

    /**
     * @param  string  $deliverAt  as the screen sends it: "2026-11-17T08:00" or "2026-11-17 08:00"
     */
    public function create(
        User $by,
        Customer $institution,
        Product $product,
        string $deliverAt,
        string $weightKg,
        string $unitPrice,
        string $notes,
        string $requestToken,
    ): Order {
        Gate::forUser($by)->authorize(Permission::ManageInstitutionInvoices->value);

        $this->ensureValidToken($requestToken);

        $done = Order::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameOrder($done, $by);
        }

        if (! $institution->isInstitution() || ! $institution->is_active) {
            throw ValidationException::withMessages(['customer' => 'اختر مؤسسة فعّالة.']);
        }

        if (! $product->is_active) {
            throw ValidationException::withMessages(['product' => "{$product->name} موقوف."]);
        }

        $terms = $this->prepare($deliverAt, $weightKg, $unitPrice, $notes);

        try {
            return DB::transaction(function () use ($by, $institution, $product, $terms, $requestToken): Order {
                $institution = Customer::query()->lockForUpdate()->findOrFail($institution->id);
                $this->ensureWithinCreditLimit($institution, InvoiceItem::lineTotal($terms['weight_kg'], $terms['unit_price']));

                return $this->causer->withCauser($by, fn (): Order => Order::create([
                    'customer_id' => $institution->id,
                    'product_id' => $product->id,
                    ...$terms,
                    'status' => OrderStatus::New,
                    'created_by' => $by->id,
                    'request_token' => $requestToken,
                ]));
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Order::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameOrder($done, $by) : throw $exception;
        }
    }

    /**
     * Change what was agreed while the order is open. Only what really
     * changed reaches the log, with its value before and after.
     */
    public function update(User $by, Order $order, string $deliverAt, string $weightKg, string $unitPrice, string $notes): Order
    {
        Gate::forUser($by)->authorize(Permission::ManageInstitutionInvoices->value);

        $terms = $this->prepare($deliverAt, $weightKg, $unitPrice, $notes);

        return DB::transaction(function () use ($by, $order, $terms): Order {
            $order = $this->lockedOpen($order);
            $before = $order->estimatedTotal();
            $after = InvoiceItem::lineTotal($terms['weight_kg'], $terms['unit_price']);

            // Only more needs room: a new time or a smaller order is never refused.
            if (bccomp($after, $before, 2) > 0) {
                $institution = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
                $this->ensureWithinCreditLimit($institution, $after, except: $order);
            }

            $this->causer->withCauser($by, fn (): bool => $order->update($terms));

            return $order;
        });
    }

    /**
     * Move an open order between new, preparing and ready, either way: the
     * bakery starts on it, sets it aside, or takes back a button pressed by
     * mistake. Delivered and cancelled have their own steps.
     */
    public function moveTo(User $by, Order $order, OrderStatus $status): Order
    {
        if (Gate::forUser($by)->none([Permission::UpdateOrderStatus->value, Permission::ManageInstitutionInvoices->value])) {
            throw new AuthorizationException('لا تملك صلاحية تحديث حالة الطلبات.');
        }

        if (! $status->isOpen()) {
            throw ValidationException::withMessages(['status' => 'الطلب يُسلَّم أو يُلغى من خطوته الخاصة.']);
        }

        return DB::transaction(function () use ($by, $order, $status): Order {
            $order = $this->lockedOpen($order);
            $from = $order->status;

            if ($from === $status) {
                return $order;   // pressed twice: nothing to change
            }

            $order->update(['status' => $status]);

            ActivityLog::record(ActivityDescription::OrderStatusChanged, $order, [
                'old' => ['status' => $from->value],
                'attributes' => ['status' => $status->value],
            ], causer: $by);

            return $order;
        });
    }

    /**
     * The order will not happen. It stays, with who cancelled it and why.
     * (An order with a payment in advance also needs the refund: 6.6.)
     */
    public function cancel(User $by, Order $order, string $reason): Order
    {
        Gate::forUser($by)->authorize(Permission::ManageInstitutionInvoices->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $order, $reason): Order {
            $order = $this->lockedOpen($order);

            $order->update([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancelled_reason' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::OrderCancelled, $order, [
                'attributes' => ['weight_kg' => $order->weight_kg, 'note' => $reason],
            ], causer: $by);

            // What was paid ahead for it is no longer kept for it: taken off what the institution owes at once.
            $this->payments->applyCredit($order->customer, $by);

            return $order;
        });
    }

    /**
     * The bread is handed over: the order is delivered and its invoice is
     * issued, in one operation. The invoice is made from the weight actually
     * delivered (more or less than asked, as it happens) at the agreed price,
     * rounded like any invoice, unpaid, and due after the institution's
     * payment terms. Its number comes from the same series as every invoice.
     *
     * Delivered from any open status: a "ready" never pressed must not keep
     * the van at the door. The same request twice delivers once. Who took
     * the bread goes on the invoice when it is known as it is handed over.
     */
    public function deliver(User $by, Order $order, string $deliveredKg, string $requestToken, string $recipientName = ''): Invoice
    {
        Gate::forUser($by)->authorize(Permission::ManageInstitutionInvoices->value);

        $this->ensureValidToken($requestToken);
        $recipient = $this->recipientName($recipientName);

        $done = Invoice::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameDelivery($done, $order, $by);
        }

        $figures = $this->deliveryFigures($deliveredKg, $order->unit_price);

        try {
            return DB::transaction(function () use ($by, $order, $figures, $recipient, $requestToken): Invoice {
                $order = $this->lockedOpen($order);

                // The same delivery sent twice at once waited here for the first.
                $deliveredMeanwhile = Invoice::query()->where('request_token', $requestToken)->first();

                if ($deliveredMeanwhile !== null) {
                    return $this->sameDelivery($deliveredMeanwhile, $order, $by);
                }

                $order->load(['customer', 'product']);
                ['weight' => $weight, 'subtotal' => $subtotal, 'total' => $total] = $this->deliveryFigures($figures['weight'], $order->unit_price);

                $invoice = $this->sequences->issue(SequenceName::Invoices, fn (int $number): Invoice => Invoice::create([
                    'number' => $number,
                    'type' => InvoiceType::Institution,
                    'status' => InvoiceStatus::Unpaid,
                    'customer_id' => $order->customer_id,
                    'order_id' => $order->id,
                    'recipient_name' => $recipient,
                    'issued_at' => now(),
                    'issued_by' => $by->id,
                    'subtotal' => $subtotal,
                    'discount' => '0.00',
                    'rounding' => bcsub($total, $subtotal, 2),
                    'total' => $total,
                    'paid' => '0.00',
                    'due_date' => today()->addDays($order->customer->paymentTermsDays()),
                    'issuer' => $this->settings->institutionIssuerSnapshot(),
                    'request_token' => $requestToken,
                ]));

                $invoice->items()->create([
                    'product_id' => $order->product_id,
                    'kind' => InvoiceItemKind::Product,
                    'description' => $order->product->name,
                    'quantity' => $weight,
                    'unit' => $order->product->unit,
                    'unit_price' => $order->unit_price,
                    'total' => $subtotal,
                ]);

                $order->update([
                    'status' => OrderStatus::Delivered,
                    'invoice_id' => $invoice->id,
                    'delivered_at' => now(),
                    'delivered_by' => $by->id,
                ]);

                ActivityLog::record(ActivityDescription::OrderDelivered, $order, [
                    'attributes' => array_filter([
                        'weight_kg' => $order->weight_kg,
                        'delivered_kg' => $weight,
                        'number' => (string) $invoice->number,
                        'total' => $total,
                        'due_date' => $invoice->due_date?->toDateString(),
                        'recipient_name' => $recipient,
                    ], fn (?string $value): bool => $value !== null),
                ], causer: $by);

                // A payment ahead for this order, or other credit: taken off at once.
                $this->payments->applyCredit($order->customer, $by);

                return $invoice->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Invoice::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameDelivery($done, $order, $by) : throw $exception;
        }
    }

    /**
     * An institution takes its bread now, with no order before: the order is
     * taken and delivered at once, so its invoice is issued on the spot. All
     * or nothing: a delivery refused (a weight that rounds to nothing) leaves
     * no order behind. The order and its invoice share the request token, so
     * the same request twice delivers once.
     */
    public function deliverNow(
        User $by,
        Customer $institution,
        Product $product,
        string $weightKg,
        string $unitPrice,
        string $notes,
        string $requestToken,
        string $recipientName = '',
    ): Invoice {
        Gate::forUser($by)->authorize(Permission::ManageInstitutionInvoices->value);

        $this->ensureValidToken($requestToken);
        $this->recipientName($recipientName);   // refused before the order is taken

        $done = Invoice::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->issued_by === $by->id && $done->order_id !== null
                ? $done
                : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return DB::transaction(function () use ($by, $institution, $product, $weightKg, $unitPrice, $notes, $requestToken, $recipientName): Invoice {
            $order = $this->create($by, $institution, $product, now()->format('Y-m-d H:i'), $weightKg, $unitPrice, $notes, $requestToken);

            return $this->deliver($by, $order, $weightKg, $requestToken, $recipientName);
        });
    }

    /**
     * Who took the bread, as typed: optional, since the bakery's driver may
     * take it and the name is then written on the printed invoice by hand.
     */
    private function recipientName(string $typed): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $typed));

        if ($name === '') {
            return null;
        }

        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['recipient_name' => 'اكتب اسم المستلم كاملاً (من 3 أحرف حتى 120)، أو اتركه فارغاً.']);
        }

        return $name;
    }

    /**
     * What delivering this weight at this price comes to, without saving:
     * the screens show it for review, and deliver() issues the same.
     *
     * @return array{weight: string, subtotal: string, total: string}
     */
    public function deliveryFigures(string $deliveredKg, string $unitPrice): array
    {
        $weight = $this->weight($deliveredKg);
        $subtotal = InvoiceItem::lineTotal($weight, $this->price($unitPrice));
        $total = Money::roundToStep($subtotal, $this->settings->get(SettingKey::RoundingStep));

        if (bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['weight_kg' => 'الوزن صغير جداً: الفاتورة بعد التقريب صفر.']);
        }

        return ['weight' => $weight, 'subtotal' => $subtotal, 'total' => $total];
    }

    /**
     * An institution pays ahead for its order, before delivery. The money
     * waits for the order: on delivery it is taken off the order's invoice
     * (PaymentService::applyCredit()); if the order is cancelled it is the
     * institution's credit, taken off what it owes at once. A transfer is pending unless whoever records
     * it may confirm transfers. The same request twice records it once.
     */
    public function receiveAdvance(
        User $by,
        Order $order,
        string $amount,
        PaymentMethod $method,
        ?TransferMethod $transferMethod,
        ?string $reference,
        string $requestToken,
    ): Payment {
        Gate::forUser($by)->authorize(Permission::RecordPayments->value);

        $this->ensureValidToken($requestToken);

        $done = Payment::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameAdvance($done, $order, $by);
        }

        $amount = Numbers::normalizeDigits(trim($amount));

        try {
            return DB::transaction(function () use ($by, $order, $amount, $method, $transferMethod, $reference, $requestToken): Payment {
                $order = $this->lockedOpen($order);

                // The same payment sent twice at once waited here for the first.
                $paidMeanwhile = Payment::query()->where('request_token', $requestToken)->first();

                if ($paidMeanwhile !== null) {
                    return $this->sameAdvance($paidMeanwhile, $order, $by);
                }

                return $this->payments->receive(
                    receiver: $by,
                    amount: $amount,
                    method: $method,
                    allocations: [],
                    transferMethod: $transferMethod,
                    reference: $reference,
                    customer: $order->customer,
                    confirmed: $method === PaymentMethod::Cash || Gate::forUser($by)->allows(Permission::ConfirmTransfers->value),
                    order: $order,
                    requestToken: $requestToken,
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Payment::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameAdvance($done, $order, $by) : throw $exception;
        }
    }

    /**
     * The payments made ahead for an order, and whether each still waits
     * for confirmation, for the order's screen.
     *
     * @return EloquentCollection<int, Payment>
     */
    public function advances(Order $order): EloquentCollection
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->where('kind', PaymentKind::Payment)
            ->with(['transferMethod', 'receivedBy'])
            ->orderBy('id')
            ->get();
    }

    /**
     * The order's invoice was cancelled (a weight typed wrong, usually): the
     * order goes back to ready, to be delivered again with the right weight.
     * The cancelled invoice keeps its link to the order, as history.
     *
     * Part of the cancellation: the caller holds the transaction and the
     * order's lock, and has cancelled the invoice just before.
     */
    public function reopenAfterCancelledInvoice(User $by, Order $order, string $reason): Order
    {
        Gate::forUser($by)->authorize(Permission::CancelInvoices->value);

        $order->update([
            'status' => OrderStatus::Ready,
            'invoice_id' => null,
            'delivered_at' => null,
            'delivered_by' => null,
        ]);

        ActivityLog::record(ActivityDescription::OrderReopened, $order, [
            'attributes' => ['weight_kg' => $order->weight_kg, 'note' => $reason],
        ], causer: $by);

        return $order;
    }

    /**
     * Check and tidy what was agreed, without saving. The screen can show
     * errors under each field; create() and update() run it again.
     *
     * @return array{deliver_at: CarbonImmutable, weight_kg: string, unit_price: string, notes: ?string}
     */
    public function prepare(string $deliverAt, string $weightKg, string $unitPrice, string $notes): array
    {
        $notes = trim($notes);

        if (mb_strlen($notes) > 500) {
            throw ValidationException::withMessages(['notes' => 'الملاحظات حتى 500 حرف.']);
        }

        return [
            'deliver_at' => $this->deliveryTime($deliverAt),
            'weight_kg' => $this->weight($weightKg),
            'unit_price' => $this->price($unitPrice),
            'notes' => $notes === '' ? null : $notes,
        ];
    }

    /**
     * From the start of today's working day (an order taken late for this
     * morning still counts) up to a year ahead (a year typed wrong).
     */
    private function deliveryTime(string $value): CarbonImmutable
    {
        $value = str_replace('T', ' ', Numbers::normalizeDigits(trim($value)));
        $time = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d H:i', $value, config('app.timezone'))
            : null;

        // createFromFormat rolls "2026-02-30" over into March: only a date that reads back the same is real.
        if ($time === null || $time->format('Y-m-d H:i') !== $value) {
            throw ValidationException::withMessages(['deliver_at' => 'اكتب موعد التسليم: التاريخ والساعة.']);
        }

        if ($time->lt(WorkDay::start(WorkDay::today()))) {
            throw ValidationException::withMessages(['deliver_at' => 'موعد التسليم مضى. اختر اليوم أو بعده.']);
        }

        if ($time->gt(now()->addYear())) {
            throw ValidationException::withMessages(['deliver_at' => 'موعد التسليم بعد أكثر من سنة. راجع السنة.']);
        }

        return $time;
    }

    private function weight(string $value): string
    {
        $value = Numbers::normalizeDigits(trim($value));

        if (preg_match('/^\d{1,4}(\.\d{1,3})?$/', $value) !== 1 || bccomp($value, '0', 3) <= 0) {
            throw ValidationException::withMessages([
                'weight_kg' => 'الوزن رقم أكبر من صفر حتى '.self::MAX_KG.' كغ، بثلاث خانات عشرية على الأكثر.',
            ]);
        }

        return bcadd($value, '0', 3);
    }

    private function price(string $value): string
    {
        $value = Numbers::normalizeDigits(trim($value));

        if (preg_match('/^\d{1,4}(\.\d{1,2})?$/', $value) !== 1 || bccomp($value, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'unit_price' => 'سعر الكيلو رقم أكبر من صفر حتى '.self::MAX_PRICE.'، بخانتين عشريتين على الأكثر.',
            ]);
        }

        return bcadd($value, '0', 2);
    }

    private function lockedOpen(Order $order): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($order->id);

        if (! $order->status->isOpen()) {
            throw ValidationException::withMessages(['status' => "الطلب #{$order->id} {$order->status->label()}، فلا يتغير."]);
        }

        return $order;
    }

    private function ensureValidToken(string $requestToken): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }
    }

    /** A delivery's token belongs to whoever sent it, for that order. */
    private function sameDelivery(Invoice $done, Order $order, User $by): Invoice
    {
        if ($done->order_id !== $order->id || $done->issued_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }

    /** A payment's token belongs to whoever sent it, for that order. */
    private function sameAdvance(Payment $done, Order $order, User $by): Payment
    {
        if ($done->order_id !== $order->id || $done->received_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }

    /** A token belongs to whoever sent it. */
    private function sameOrder(Order $done, User $by): Order
    {
        if ($done->created_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
