<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A material used with the flour in a batch (yeast, salt...), in its own
 * unit. Written with its batch and never changed or deleted.
 *
 * @property string $quantity
 */
#[Fillable(['production_batch_id', 'material_id', 'quantity'])]
class ProductionBatchMaterial extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('مادة الدفعة لا تُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('مادة الدفعة لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<ProductionBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
