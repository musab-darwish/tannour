<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * How much of a supplier payment went to one purchase. Never changed or
 * deleted.
 *
 * @property string $amount
 */
#[Fillable(['supplier_payment_id', 'purchase_id', 'amount'])]
class SupplierPaymentAllocation extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('تخصيص الدفعة لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('تخصيص الدفعة لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<SupplierPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }

    /**
     * @return BelongsTo<Purchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }
}
