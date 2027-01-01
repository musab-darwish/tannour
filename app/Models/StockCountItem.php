<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One material in a count: what was really there, and what the system
 * said at the moment it was entered. Changes only while its count is a
 * draft (the database guards that too); never deleted.
 *
 * @property ?string $actual_qty
 * @property ?string $system_qty
 * @property ?Carbon $counted_at
 */
#[Fillable(['stock_count_id', 'material_id', 'actual_qty', 'system_qty', 'counted_at', 'counted_by'])]
class StockCountItem extends Model
{
    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('بند الجرد لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actual_qty' => 'decimal:3',
            'system_qty' => 'decimal:3',
            'counted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StockCount, $this>
     */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function isCounted(): bool
    {
        return $this->actual_qty !== null;
    }

    /**
     * Real minus recorded: positive, more than the system knew (a purchase
     * never entered); negative, missing (waste, theft, a slip). Null until
     * counted.
     */
    public function difference(): ?string
    {
        return $this->isCounted() ? bcsub($this->actual_qty, $this->system_qty, 3) : null;
    }

    /**
     * A difference of more than half of what was recorded: rarely true of
     * a store, often a slip of the keys (12.5 for 1250). Shown to be
     * checked before it is approved, never refused: the count is the truth.
     */
    public function isLarge(): bool
    {
        $difference = $this->difference();

        return $difference !== null
            && bccomp($this->system_qty, '0', 3) > 0
            && bccomp(bcmul(ltrim($difference, '-'), '2', 3), $this->system_qty, 3) > 0;
    }
}
