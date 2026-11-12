<?php

namespace App\Models;

use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Support\Numbers;
use Database\Factories\FlourDepositFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A customer's flour, from the scale to the last kilo of bread drawn.
 * Changed only through the flour service, and guarded by the database
 * too (see the migration): never deleted, frozen once finished, and what
 * was paid for never rewritten.
 *
 * Weights are decimal strings with three places ("25.500"), never floats.
 *
 * @property int $receipt_number
 * @property FlourDepositStatus $status
 * @property FlourPricingMode $pricing_mode
 * @property ?int $bags_count
 * @property string $flour_kg
 * @property ?string $fee_total
 * @property ?string $bread_ratio bread kilos per flour kilo, as on the day it was paid
 * @property ?string $bread_kg_entitled
 * @property ?string $bread_kg_remaining
 * @property Carbon $received_at
 */
#[Fillable([
    'receipt_number', 'customer_id', 'status', 'pricing_mode', 'bags_count', 'flour_kg', 'received_at', 'received_by',
    'inspected_at', 'inspected_by', 'rejection_reason',
    'invoice_id', 'fee_total', 'bread_ratio', 'bread_kg_entitled', 'bread_kg_remaining', 'activated_at', 'closed_at',
    'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class FlourDeposit extends Model
{
    /** @use HasFactory<FlourDepositFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $deposit): void {
            $was = $deposit->getOriginal('status');

            if (in_array($was, [FlourDepositStatus::Rejected, FlourDepositStatus::Cancelled], true)) {
                throw new LogicException('الإيداع المرفوض أو الملغى لا يتغير.');
            }

            // A closed deposit only reopens, when its last withdrawal is corrected.
            if ($was === FlourDepositStatus::Closed && $deposit->status !== FlourDepositStatus::Active) {
                throw new LogicException('الإيداع المغلق لا يتغير إلا إذا صُحّح سحب منه.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الإيداع لا يُحذف: يُلغى بسبب.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FlourDepositStatus::class,
            'pricing_mode' => FlourPricingMode::class,
            'bags_count' => 'integer',
            'flour_kg' => 'decimal:3',
            'received_at' => 'datetime',
            'inspected_at' => 'datetime',
            'fee_total' => 'decimal:2',
            'bread_ratio' => 'decimal:3',
            'bread_kg_entitled' => 'decimal:3',
            'bread_kg_remaining' => 'decimal:3',
            'activated_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inspectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return HasMany<FlourWithdrawal, $this>
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(FlourWithdrawal::class);
    }

    /**
     * How a customer comes back for bread: the receipt number exactly, or
     * their phone or name. A number under 4 digits is a receipt number only.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $search): void
    {
        $digits = Numbers::normalizeDigits(trim($search));

        $query->where(function (Builder $query) use ($search, $digits): void {
            if (ctype_digit($digits) && strlen($digits) <= 9) {
                $query->where('receipt_number', (int) $digits);

                // "12" is a receipt, not a piece of every phone that holds those digits.
                if (strlen($digits) < 4) {
                    return;
                }
            }

            $query->orWhereHas('customer', fn (Builder $customers) => $customers->search(trim($search)));
        });
    }

    /**
     * Active, and no bread taken for this many days (since it was paid, or
     * since its last withdrawal). Only an alert: the balance never expires.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function stale(Builder $query, int $days): void
    {
        $since = now()->subDays($days);

        $query->where('status', FlourDepositStatus::Active)
            ->where('activated_at', '<', $since)
            ->whereDoesntHave('withdrawals', fn (Builder $withdrawals) => $withdrawals->where('created_at', '>=', $since));
    }

    /**
     * When bread was last taken, or when it was paid if none was taken yet.
     * Reads `withdrawals_max_created_at`: load it with
     * withMax('withdrawals', 'created_at').
     */
    public function lastActivityAt(): ?Carbon
    {
        $lastWithdrawal = $this->getAttribute('withdrawals_max_created_at');

        return $lastWithdrawal !== null ? Carbon::parse($lastWithdrawal) : $this->activated_at;
    }

    /** Bread can be drawn from it. */
    public function isActive(): bool
    {
        return $this->status === FlourDepositStatus::Active;
    }

    /** Waiting for inspection or for its fee: no money taken, no flour in the store. */
    public function isUnpaid(): bool
    {
        return in_array($this->status, [FlourDepositStatus::Pending, FlourDepositStatus::Accepted], true);
    }

    /**
     * Paid, and every kilo of bread still owed (nothing taken, or whatever
     * was taken corrected back): it can still be cancelled with its invoice.
     */
    public function isUntouched(): bool
    {
        return $this->isActive() && bccomp($this->bread_kg_remaining, $this->bread_kg_entitled, 3) === 0;
    }

    /** Bread already drawn: entitled − remaining. */
    public function breadWithdrawn(): string
    {
        return $this->bread_kg_entitled !== null
            ? bcsub($this->bread_kg_entitled, $this->bread_kg_remaining, 3)
            : '0.000';
    }
}
