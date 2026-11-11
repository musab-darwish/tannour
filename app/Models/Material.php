<?php

namespace App\Models;

use App\Enums\Unit;
use Database\Factories\MaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Something kept in stock. Its balance is the sum of its movements (see
 * StockService), never a stored number. Archived, never deleted.
 *
 * There is no materials screen yet (phase 4), so changes are not logged;
 * the screen that edits materials adds LogsActivity.
 *
 * @property ?string $code set for the materials the system relies on ("flour")
 * @property Unit $unit
 * @property string $min_stock
 */
#[Fillable(['code', 'name', 'unit', 'min_stock', 'is_active'])]
class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory;

    public const string FLOUR = 'flour';

    protected $attributes = [
        'is_active' => true,
        'min_stock' => '0',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('المادة لا تُحذف: أرشفها.'));
    }

    /**
     * The bakery's flour, created with the materials table.
     */
    public static function flour(): self
    {
        return self::query()->where('code', self::FLOUR)->firstOrFail();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'min_stock' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<StockMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
