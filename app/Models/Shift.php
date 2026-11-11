<?php

namespace App\Models;

use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A cashier's shift. Opened and closed only through App\Services\ShiftService;
 * never deleted, since the cash movements of the day point to it.
 *
 * @property Carbon $opened_at
 * @property string $opening_cash decimal as a string — never a float
 * @property ?Carbon $closed_at
 */
#[Fillable(['user_id', 'opened_at', 'opening_cash', 'closed_at', 'counted_cash', 'expected_cash', 'difference'])]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('الوردية لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'opening_cash' => 'decimal:2',
            'closed_at' => 'datetime',
            'counted_cash' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'difference' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Still open from an earlier day: a forgotten shift, or one left open by
     * a power cut. It has to be closed (cash counted) before cash sales go on.
     */
    public function isLeftOver(): bool
    {
        return $this->isOpen() && $this->opened_at->lt(today());
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('closed_at');
    }
}
