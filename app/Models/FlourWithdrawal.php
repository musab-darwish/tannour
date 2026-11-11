<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Bread drawn from a flour deposit. Recorded through FlourService;
 * never changed or deleted.
 *
 * @property string $bread_kg
 * @property ?string $remaining_after the balance right after it
 */
#[Fillable(['flour_deposit_id', 'bread_kg', 'remaining_after', 'user_id', 'request_token'])]
class FlourWithdrawal extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('السحب المسجل لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('السحب المسجل لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bread_kg' => 'decimal:3',
            'remaining_after' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<FlourDeposit, $this>
     */
    public function deposit(): BelongsTo
    {
        return $this->belongsTo(FlourDeposit::class, 'flour_deposit_id');
    }

    /**
     * @return HasOne<FlourWithdrawalReversal, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(FlourWithdrawalReversal::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
