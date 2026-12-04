<?php

namespace App\Models;

use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What arrived from a sponsor, once: a quantity of a material, or money.
 * Changed only through InitiativeReceiptService; the database lets it be
 * cancelled once, and nothing else.
 *
 * @property int $initiative_id
 * @property ?string $quantity of the material
 * @property ?string $amount money
 * @property ?string $notes
 * @property int $received_by
 * @property ?Carbon $cancelled_at
 * @property ?string $cancelled_reason
 * @property Carbon $created_at when it arrived
 */
#[Fillable([
    'initiative_id', 'material_id', 'quantity', 'amount', 'notes', 'received_by', 'request_token',
    'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class InitiativeReceipt extends Model
{
    /** Named on every stock movement it causes. */
    protected $with = ['initiative'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'amount' => 'decimal:2',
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

    /** "500 كغ طحين" or "1,000.00 ₪". */
    public function label(): string
    {
        return $this->material !== null
            ? Numbers::trimDecimal((string) $this->quantity)." {$this->material->unit->symbol()} {$this->material->name}"
            : Money::display((string) $this->amount);
    }

    /**
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
