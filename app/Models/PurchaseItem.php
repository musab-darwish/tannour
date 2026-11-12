<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of a purchase: a material, how much, and its total as written
 * on the supplier's bill. The price per unit is worked out from them, with
 * four decimals, and kept for the weighted average cost. Written with its
 * purchase and never changed or deleted.
 *
 * @property string $quantity decimal string with 3 places, in the material's unit
 * @property string $total
 * @property string $unit_price decimal string with 4 places
 */
#[Fillable(['purchase_id', 'material_id', 'quantity', 'total', 'unit_price'])]
class PurchaseItem extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('بند فاتورة الشراء لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('بند فاتورة الشراء لا يُحذف.'));
    }

    /**
     * The price per unit of a line: total ÷ quantity, rounded half up to
     * four decimals.
     */
    public static function unitPrice(string $total, string $quantity): string
    {
        return bcround(bcdiv($total, $quantity, 8), 4);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'total' => 'decimal:2',
            'unit_price' => 'decimal:4',
        ];
    }

    /**
     * @return BelongsTo<Purchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
