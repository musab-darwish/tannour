<?php

namespace App\Models;

use App\Support\Numbers;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An initiative's bread that left without being sold: given out for free,
 * or spoiled. Changed only through InitiativeBreadService; the database
 * lets it be cancelled once, and nothing else.
 *
 * @property int $initiative_id
 * @property string $bread_kg
 * @property ?string $organization who it was given to; null when it spoiled
 * @property ?string $location the camp or shelter
 * @property ?string $receiver who took it
 * @property ?string $proof_path a photo of the delivery, on the private disk
 * @property ?string $waste_reason why it spoiled; null when it was given out
 * @property int $recorded_by
 * @property ?Carbon $cancelled_at
 * @property ?string $cancelled_reason
 * @property Carbon $created_at when it left
 */
#[Fillable([
    'initiative_id', 'bread_kg', 'organization', 'location', 'receiver', 'proof_path', 'waste_reason', 'recorded_by',
    'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class InitiativeBreadExit extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bread_kg' => 'decimal:3',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isWaste(): bool
    {
        return $this->waste_reason !== null;
    }

    /** "20 كغ إلى جمعية الأمل" or "3 كغ تالف". */
    public function label(): string
    {
        return Numbers::trimDecimal($this->bread_kg).' كغ '.($this->isWaste() ? 'تالف' : "إلى {$this->organization}");
    }

    /**
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
