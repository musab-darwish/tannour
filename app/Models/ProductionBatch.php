<?php

namespace App\Models;

use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use Database\Factories\ProductionBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A batch of baking: the flour in, the other materials with it, the good
 * bread out and what was spoiled in the oven. Recorded through
 * ProductionService, which takes the flour and materials out of stock.
 * Guarded by the database too: never deleted, never rewritten, frozen
 * once decided.
 *
 * @property ?int $initiative_id whose flour it was; null: the bakery's
 * @property string $flour_kg
 * @property string $bread_kg good bread
 * @property string $waste_kg spoiled in baking (burnt, misshapen)
 * @property string $bread_ratio bread kilos per flour kilo, as on the day it was baked
 * @property Carbon $produced_at
 * @property ProductionBatchStatus $status
 * @property ?Carbon $decided_at
 * @property ?string $decision_note
 * @property ?QualityRating $quality how the bread came out; set only when confirmed (none on batches confirmed before 5.4)
 * @property ?string $quality_note why, always there when bad
 */
#[Fillable([
    'product_id', 'initiative_id', 'flour_kg', 'bread_kg', 'waste_kg', 'bread_ratio', 'produced_at', 'recorded_by',
    'status', 'decided_at', 'decided_by', 'decision_note', 'quality', 'quality_note', 'request_token',
])]
class ProductionBatch extends Model
{
    /** @use HasFactory<ProductionBatchFactory> */
    use HasFactory;

    /** What may change after it is recorded: the monitor's decision, or its withdrawal. */
    private const array CHANGEABLE = ['status', 'decided_at', 'decided_by', 'decision_note', 'quality', 'quality_note', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $batch): void {
            if ($batch->getOriginal('status') !== ProductionBatchStatus::Pending) {
                throw new LogicException('دفعة الإنتاج بعد تأكيدها أو رفضها أو إلغائها لا تتغير.');
            }

            $rewritten = array_diff(array_keys($batch->getDirty()), self::CHANGEABLE);

            if ($rewritten !== []) {
                throw new LogicException('دفعة الإنتاج المسجلة لا يُعاد كتابتها: '.implode('، ', $rewritten).'.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('دفعة الإنتاج لا تُحذف: تُلغى أو تُرفض بسبب.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'flour_kg' => 'decimal:3',
            'bread_kg' => 'decimal:3',
            'waste_kg' => 'decimal:3',
            'bread_ratio' => 'decimal:3',
            'produced_at' => 'datetime',
            'status' => ProductionBatchStatus::class,
            'decided_at' => 'datetime',
            'quality' => QualityRating::class,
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
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * The materials used with the flour.
     *
     * @return HasMany<ProductionBatchMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(ProductionBatchMaterial::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The bread the flour should have made: flour × the ratio of the day. */
    public function expectedBread(): string
    {
        return bcround(bcmul($this->flour_kg, $this->bread_ratio, 6), 3);
    }

    /**
     * What is missing from the expected bread, beyond what was spoiled in
     * baking: expected − good bread − spoiled. Positive is a loss with no
     * explanation; negative, more bread than the flour should give.
     */
    public function unexplainedLoss(): string
    {
        return bcsub(bcsub($this->expectedBread(), $this->bread_kg, 3), $this->waste_kg, 3);
    }
}
