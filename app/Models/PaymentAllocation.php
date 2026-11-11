<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * How much of a payment went to one invoice. Written with the payment and
 * never changed or deleted.
 *
 * @property string $amount
 */
#[Fillable(['payment_id', 'invoice_id', 'amount'])]
class PaymentAllocation extends Model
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
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
