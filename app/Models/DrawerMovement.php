<?php

namespace App\Models;

use App\Enums\DrawerDirection;
use Database\Factories\DrawerMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Cash put into or taken out of a shift's drawer, outside sales and
 * refunds. Recorded through ShiftService; never changed or deleted.
 *
 * @property DrawerDirection $direction
 * @property string $amount
 */
#[Fillable(['shift_id', 'direction', 'amount', 'note', 'recorded_by'])]
class DrawerMovement extends Model
{
    /** @use HasFactory<DrawerMovementFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('حركة الدرج لا تُعدَّل: سجّل حركة معاكسة.'));
        static::deleting(fn (): never => throw new LogicException('حركة الدرج لا تُحذف: سجّل حركة معاكسة.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => DrawerDirection::class,
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
