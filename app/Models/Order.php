<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An institution's order: how much bread, when, at what agreed price.
 * Changed only through OrderService. Guarded by the database too: never
 * deleted, its institution and bread fixed, frozen once delivered or
 * cancelled.
 *
 * Edits to what was agreed (time, weight, price, notes) reach the activity
 * log through the model, with the values before and after; a move between
 * statuses and a cancellation are logged by the service, with their own
 * wording.
 *
 * @property Carbon $deliver_at
 * @property string $weight_kg what the institution asked for
 * @property string $unit_price agreed per kilo
 * @property ?string $notes
 * @property OrderStatus $status
 * @property ?int $invoice_id the current invoice, once delivered
 * @property ?Carbon $delivered_at
 * @property ?Carbon $cancelled_at
 * @property ?string $cancelled_reason
 */
#[Fillable([
    'customer_id', 'product_id', 'deliver_at', 'weight_kg', 'unit_price', 'notes', 'status',
    'invoice_id', 'delivered_at', 'delivered_by', 'created_by', 'request_token',
    'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, LogsActivity;

    /** What may change while the order is open. The rest is fixed from the start. */
    private const array CHANGEABLE = [
        'deliver_at', 'weight_kg', 'unit_price', 'notes', 'status',
        'invoice_id', 'delivered_at', 'delivered_by', 'cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $order): void {
            if (! OrderStatus::from($order->getRawOriginal('status'))->isOpen() && ! $order->isReopeningAfterCancelledInvoice()) {
                throw new LogicException('الطلب بعد تسليمه أو إلغائه لا يتغير.');
            }

            $fixed = array_diff(array_keys($order->getDirty()), self::CHANGEABLE);

            if ($fixed !== []) {
                throw new LogicException('المؤسسة والمنتج ومن أنشأ الطلب لا تتغير: '.implode('، ', $fixed).'.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الطلب لا يُحذف: يُلغى بسبب.'));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Institutions)
            ->logOnly(['deliver_at', 'weight_kg', 'unit_price', 'notes'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::OrderCreated->value,
                default => ActivityDescription::OrderUpdated->value,
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deliver_at' => 'datetime',
            'weight_kg' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'status' => OrderStatus::class,
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * The institution.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Issued on delivery (6.3).
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Invoices issued for it, the current one and any cancelled before it.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The one way back from delivered: to ready, its invoice cancelled and
     * dropped, nothing else touched (the database holds to the same rule).
     */
    private function isReopeningAfterCancelledInvoice(): bool
    {
        return $this->getRawOriginal('status') === OrderStatus::Delivered->value
            && $this->status === OrderStatus::Ready
            && $this->invoice_id === null
            && array_diff(array_keys($this->getDirty()), ['status', 'invoice_id', 'delivered_at', 'delivered_by', 'updated_at']) === []
            && Invoice::query()->whereKey($this->getRawOriginal('invoice_id'))->where('status', InvoiceStatus::Cancelled)->exists();
    }

    /**
     * What the order comes to as asked: weight × agreed price, to the agora.
     * The invoice is made from the weight actually delivered.
     */
    public function estimatedTotal(): string
    {
        return bcround(bcmul($this->weight_kg, $this->unit_price, 5), 2);
    }
}
