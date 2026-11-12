<?php

namespace App\Models;

use App\Enums\SupplierPaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What a supplier gave back when a paid purchase was cancelled: all that
 * was paid on it, once. Recorded by PurchaseService::cancel(); never
 * changed or deleted.
 *
 * @property string $amount
 * @property SupplierPaymentMethod $method where the money went: a drawer, outside it, or a transfer
 * @property ?string $reference
 * @property Carbon $received_at
 */
#[Fillable(['purchase_id', 'supplier_id', 'amount', 'method', 'shift_id', 'reference', 'received_at', 'recorded_by'])]
class SupplierRefund extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('ردّ المورد لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('ردّ المورد لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => SupplierPaymentMethod::class,
            'received_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Purchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** "نقداً إلى درج وردية سامي" / "تحويل OUT-9": where the money went, in words. */
    public function methodLabel(): string
    {
        return match ($this->method) {
            SupplierPaymentMethod::DrawerCash => 'نقداً إلى درج وردية '.($this->shift?->user?->name ?? ''),
            SupplierPaymentMethod::OtherCash => 'نقداً خارج الدرج',
            SupplierPaymentMethod::Transfer => 'تحويل '.$this->reference,
        };
    }
}
