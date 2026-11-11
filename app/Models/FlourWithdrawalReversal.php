<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Bread given back to a balance because a withdrawal was wrong. Recorded
 * through FlourService; never changed or deleted; one per withdrawal.
 *
 * @property string $bread_kg
 */
#[Fillable(['flour_withdrawal_id', 'bread_kg', 'reason', 'user_id'])]
class FlourWithdrawalReversal extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('التصحيح المسجل لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('التصحيح المسجل لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bread_kg' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<FlourWithdrawal, $this>
     */
    public function withdrawal(): BelongsTo
    {
        return $this->belongsTo(FlourWithdrawal::class, 'flour_withdrawal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
