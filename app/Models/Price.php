<?php

namespace App\Models;

use App\Enums\PriceType;
use Database\Factories\PriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One price, from the moment it starts to apply. Never edited or deleted
 * (also enforced by database triggers): a change is a new Price.
 *
 * @property PriceType $type
 * @property string $value decimal as a string, e.g. "6.50" — never a float
 */
#[Fillable(['type', 'value', 'effective_from', 'note', 'created_by'])]
class Price extends Model
{
    /** @use HasFactory<PriceFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('السعر المحفوظ لا يُعدَّل: أضف سعراً جديداً.'));
        static::deleting(fn (): never => throw new LogicException('السعر المحفوظ لا يُحذف: أضف سعراً جديداً.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PriceType::class,
            'value' => 'decimal:2',
            'effective_from' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isUpcoming(): bool
    {
        return $this->effective_from->isFuture();
    }
}
