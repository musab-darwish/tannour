<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\SettingKey;
use App\Enums\Unit;
use App\Services\SettingsService;
use Database\Factories\MaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Something kept in stock. Its balance is the sum of its movements (see
 * StockService), never a stored number. Archived, never deleted.
 *
 * Changed only through MaterialService; every change reaches the activity
 * log through the model.
 *
 * @property ?string $code set for the materials the system relies on ("flour")
 * @property Unit $unit
 * @property string $min_stock
 * @property bool $is_active
 */
#[Fillable(['code', 'name', 'unit', 'min_stock', 'is_active'])]
class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory, LogsActivity;

    public const string FLOUR = 'flour';

    protected $attributes = [
        'is_active' => true,
        'min_stock' => '0',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('المادة لا تُحذف: أوقفها.'));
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

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Stock)
            ->logOnly(['name', 'unit', 'min_stock', 'is_active'])
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['updated_at'])
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::MaterialCreated->value,
                default => ActivityDescription::MaterialUpdated->value,
            });
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * One the system itself relies on (flour): it is never switched off,
     * and its unit never changes.
     */
    public function isSystem(): bool
    {
        return $this->code !== null;
    }

    public function isFlour(): bool
    {
        return $this->code === self::FLOUR;
    }

    /**
     * Below this it is time to buy. Flour's is the "أقل كمية طحين" setting,
     * the one place it is kept; the others have their own.
     */
    public function minimum(): string
    {
        return $this->isFlour()
            ? app(SettingsService::class)->get(SettingKey::MinFlourStockKg)
            : $this->min_stock;
    }

    /** In use, with a minimum set, and fallen below it. */
    public function isLow(string $balance): bool
    {
        $minimum = $this->minimum();

        return $this->is_active && bccomp($minimum, '0', 3) > 0 && bccomp($balance, $minimum, 3) < 0;
    }

    /**
     * @return HasMany<StockMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
