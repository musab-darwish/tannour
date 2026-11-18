<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * An institution's orders, before delivery: taking one, changing what was
 * agreed, moving it through the bakery, and cancelling it.
 *
 * Whoever handles institution invoices (the cashier) takes, changes and
 * cancels orders; whoever updates order statuses (the production manager)
 * moves them between new, preparing and ready. Delivering, which issues
 * the invoice, comes in 6.3.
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
     * What an institution owes now, and how much of it is past its due date:
     * shown while taking its order, in place of a debt limit (decided for
     * phase 6). Only confirmed payments count, as on the invoice itself.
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

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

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
            return $this->causer->withCauser($by, fn (): Order => Order::create([
                'customer_id' => $institution->id,
                'product_id' => $product->id,
                ...$terms,
                'status' => OrderStatus::New,
                'created_by' => $by->id,
                'request_token' => $requestToken,
            ]));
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

            return $order;
        });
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

    /** A token belongs to whoever sent it. */
    private function sameOrder(Order $done, User $by): Order
    {
        if ($done->created_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
