<?php

namespace App\Models;

use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * A quantity of a material in or out, with what caused it. Recorded
 * through StockService; never changed or deleted.
 *
 * @property StockDirection $direction
 * @property string $quantity decimal string with 3 places
 * @property StockMovementType $type
 */
#[Fillable(['material_id', 'direction', 'quantity', 'type', 'source_type', 'source_id', 'note', 'user_id'])]
class StockMovement extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('حركة المخزون لا تُعدَّل: سجّل حركة معاكسة.'));
        static::deleting(fn (): never => throw new LogicException('حركة المخزون لا تُحذف: سجّل حركة معاكسة.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => StockDirection::class,
            'quantity' => 'decimal:3',
            'type' => StockMovementType::class,
        ];
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * What caused it, in words ("إيصال طحين 12"), or null for a movement
     * entered by hand (its note says why).
     */
    public function sourceLabel(): ?string
    {
        return match (true) {
            $this->source instanceof FlourDeposit => "إيصال طحين {$this->source->receipt_number}",
            $this->source instanceof Purchase => "مشتريات {$this->source->number}",
            $this->source instanceof StockCount => "الجرد #{$this->source->id}",
            $this->source instanceof InitiativeReceipt => "مبادرة {$this->source->initiative->name}",
            $this->source instanceof ProductionBatch => "دفعة الإنتاج #{$this->source->id}",
            default => null,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
