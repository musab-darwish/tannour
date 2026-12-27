<?php

namespace App\Models;

use App\Support\WorkDay;
use Database\Factories\ShiftFactory;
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
 * A cashier's shift. Opened and closed only through App\Services\ShiftService;
 * never deleted, since the cash movements of the day point to it.
 *
 * @property Carbon $opened_at
 * @property string $opening_cash decimal as a string — never a float
 * @property ?Carbon $closed_at
 * @property ?string $counted_cash set when closed, like the three below
 * @property ?string $expected_cash
 * @property ?string $difference counted − expected: negative is a shortage
 * @property ?string $cash_left what stays in the drawer for the next shift
 */
#[Fillable(['user_id', 'opened_at', 'opening_cash', 'closed_at', 'counted_cash', 'expected_cash', 'difference', 'cash_left', 'closed_by', 'close_note'])]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $shift): void {
            if ($shift->getOriginal('closed_at') !== null) {
                throw new LogicException('الوردية المغلقة لا تتغير.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الوردية لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'opening_cash' => 'decimal:2',
            'closed_at' => 'datetime',
            'counted_cash' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'difference' => 'decimal:2',
            'cash_left' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<DrawerMovement, $this>
     */
    public function drawerMovements(): HasMany
    {
        return $this->hasMany(DrawerMovement::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** Closed by someone other than its own cashier (a forgotten shift). */
    public function wasClosedByAnother(): bool
    {
        return $this->closed_by !== null && $this->closed_by !== $this->user_id;
    }

    /**
     * Its start was written by hand, after an outage: it says it opened
     * before the moment it was recorded.
     */
    public function wasOpenedLate(): bool
    {
        return $this->created_at !== null && $this->created_at->gte($this->opened_at->copy()->addMinute());
    }

    /**
     * Its end was written by hand, after an outage or once remembered: it
     * says it closed before the moment that was recorded. A closed shift
     * never changes (a trigger), so its last update is that moment.
     */
    public function wasClosedLate(): bool
    {
        return $this->closed_at !== null && $this->updated_at !== null && $this->updated_at->gte($this->closed_at->copy()->addMinute());
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Counted − expected, for a closed shift: negative is a shortage. The
     * database sets it together with the close (CHECK), so an open shift
     * asking for it is a programming mistake.
     */
    public function closingDifference(): string
    {
        return $this->difference ?? throw new LogicException('الوردية لم تُغلق بعد، فلا فرق لها.');
    }

    /**
     * Still open from an earlier working day: a forgotten shift, or one left
     * open by a power cut. It has to be closed (cash counted) before cash
     * sales go on. The day is the working day (it starts at 4 am by
     * default), so a shift opened at 10 pm still takes cash after midnight.
     */
    public function isLeftOver(): bool
    {
        return $this->isOpen() && $this->opened_at->lt(WorkDay::start(WorkDay::today()));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    /**
     * Open and opened this working day: the drawers cash can move through
     * (the opposite of isLeftOver()).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->whereNull('closed_at')->where('opened_at', '>=', WorkDay::start(WorkDay::today()));
    }
}
