<?php

namespace App\Models;

use App\Enums\StockCountStatus;
use Database\Factories\StockCountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A stock count: the materials counted, what was really there and what the
 * system said at that moment. Changed only through StockCountService, and
 * guarded by the database too (see the migration): one open at a time,
 * frozen once finished, never deleted.
 *
 * @property StockCountStatus $status
 * @property ?Carbon $submitted_at
 * @property ?Carbon $decided_at
 * @property ?string $decision_note
 */
#[Fillable(['status', 'started_by', 'submitted_at', 'submitted_by', 'decided_at', 'decided_by', 'decision_note'])]
class StockCount extends Model
{
    /** @use HasFactory<StockCountFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $count): void {
            if (! $count->getOriginal('status')->isOpen()) {
                throw new LogicException('الجرد المنتهي لا يتغير.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الجرد لا يُحذف: يُلغى بسبب.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StockCountStatus::class,
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<StockCountItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isDraft(): bool
    {
        return $this->status === StockCountStatus::Draft;
    }
}
