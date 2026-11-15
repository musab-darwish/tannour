<?php

namespace App\Models;

use Database\Factories\ProductCountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A daily bread count: what was left of a bread, weighed, against what the
 * records say should be left since the previous count. Made through
 * ProductCountService. Final once saved, in the database too.
 *
 * @property Carbon $work_day
 * @property Carbon $counted_at
 * @property bool $is_opening the very first count of the bread: the opening balance, nothing to compare
 * @property string $opening_kg what the previous count found
 * @property string $produced_kg
 * @property string $sold_kg
 * @property string $withdrawn_kg bread taken from flour balances, net of corrections
 * @property string $delivered_kg to institutions (phase 6)
 * @property string $distributed_kg free, from initiatives (phase 7)
 * @property string $waste_kg spoiled after baking (stale, burnt), thrown away at the count
 * @property ?string $waste_reason
 * @property string $expected_kg
 * @property string $actual_kg
 * @property string $difference_kg actual − expected: below zero, bread left unrecorded
 */
#[Fillable([
    'product_id', 'work_day', 'counted_at', 'is_opening', 'opening_kg', 'produced_kg', 'sold_kg', 'withdrawn_kg',
    'delivered_kg', 'distributed_kg', 'waste_kg', 'waste_reason', 'expected_kg', 'actual_kg', 'difference_kg',
    'counted_by', 'request_token',
])]
class ProductCount extends Model
{
    /** @use HasFactory<ProductCountFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('عدّ الخبز نهائي بعد حفظه.'));
        static::deleting(fn (): never => throw new LogicException('عدّ الخبز لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_day' => 'date',
            'counted_at' => 'datetime',
            'is_opening' => 'boolean',
            'opening_kg' => 'decimal:3',
            'produced_kg' => 'decimal:3',
            'sold_kg' => 'decimal:3',
            'withdrawn_kg' => 'decimal:3',
            'delivered_kg' => 'decimal:3',
            'distributed_kg' => 'decimal:3',
            'waste_kg' => 'decimal:3',
            'expected_kg' => 'decimal:3',
            'actual_kg' => 'decimal:3',
            'difference_kg' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
