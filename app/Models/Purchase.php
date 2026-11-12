<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use Database\Factories\PurchaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A supplier's bill: what the bakery bought, when, for how much. Recorded
 * through PurchaseService, which brings each line into stock. Guarded by
 * the database too (see the migration): never deleted, what was bought
 * never rewritten, frozen once cancelled.
 *
 * Its status says how much of it was paid, as an invoice's does.
 *
 * @property int $number the bakery's own number for it
 * @property ?string $supplier_reference the number on the supplier's paper
 * @property Carbon $purchased_on
 * @property string $total
 * @property string $paid
 * @property InvoiceStatus $status
 * @property bool $is_daily a cashier's small buy, paid at once from their drawer
 */
#[Fillable([
    'number', 'supplier_id', 'supplier_reference', 'purchased_on', 'total', 'paid', 'status', 'is_daily', 'recorded_by',
    'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class Purchase extends Model
{
    /** @use HasFactory<PurchaseFactory> */
    use HasFactory;

    /** What may change after it is recorded: how it is paid, or its cancellation. */
    private const array CHANGEABLE = ['status', 'paid', 'cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $purchase): void {
            if ($purchase->getOriginal('status') === InvoiceStatus::Cancelled) {
                throw new LogicException('فاتورة الشراء الملغاة لا تتغير.');
            }

            $rewritten = array_diff(array_keys($purchase->getDirty()), self::CHANGEABLE);

            if ($rewritten !== []) {
                throw new LogicException('فاتورة الشراء المسجلة لا يُعاد كتابتها: '.implode('، ', $rewritten).'.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('فاتورة الشراء لا تُحذف: تُلغى بسبب.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purchased_on' => 'date',
            'total' => 'decimal:2',
            'paid' => 'decimal:2',
            'status' => InvoiceStatus::class,
            'is_daily' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<PurchaseItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    /**
     * What the supplier gave back when it was cancelled after being paid.
     *
     * @return HasOne<SupplierRefund, $this>
     */
    public function refund(): HasOne
    {
        return $this->hasOne(SupplierRefund::class);
    }

    /**
     * What each supplier payment put towards it.
     *
     * @return HasMany<SupplierPaymentAllocation, $this>
     */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    /**
     * The stock it brought in (and, once cancelled, took back out).
     *
     * @return MorphMany<StockMovement, $this>
     */
    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'source');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === InvoiceStatus::Cancelled;
    }

    /** What is still owed to the supplier for it. */
    public function due(): string
    {
        return $this->isCancelled() ? '0.00' : bcsub($this->total, $this->paid, 2);
    }
}
