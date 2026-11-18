<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * How much of an institution's payment was given back to it from its
 * credit, by one refund. Written with the refund and never changed or
 * deleted: that money is never spread over an invoice again.
 *
 * @property string $amount
 */
#[Fillable(['refund_id', 'payment_id', 'amount'])]
class CreditRefund extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('ردّ الرصيد لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('ردّ الرصيد لا يُحذف.'));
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
     * The refund the money left in.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'refund_id');
    }

    /**
     * The payment the money had come in with.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
