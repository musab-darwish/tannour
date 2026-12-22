<?php

namespace App\Models;

use App\Enums\SupplierPaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Money spent that is not a purchase of materials, perhaps from an
 * initiative's money. Recorded through ExpenseService; never deleted, and
 * never changed except to be cancelled once (also enforced by database
 * triggers).
 *
 * @property int $expense_category_id
 * @property string $amount
 * @property CarbonImmutable $spent_on
 * @property SupplierPaymentMethod $method where the money came from
 * @property ?int $shift_id the drawer it came out of
 * @property ?string $reference the transfer's number
 * @property ?string $note
 * @property ?int $initiative_id paid from this initiative's money
 * @property ?int $payroll_id the payroll it paid (payroll category only)
 * @property int $recorded_by
 * @property ?CarbonImmutable $cancelled_at
 * @property ?string $cancelled_reason
 */
#[Fillable(['expense_category_id', 'amount', 'spent_on', 'method', 'shift_id', 'reference', 'note', 'initiative_id', 'payroll_id', 'recorded_by', 'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason'])]
class Expense extends Model
{
    protected static function booted(): void
    {
        // Only cancelling, once: nothing else about an expense changes.
        static::updating(function (self $expense): void {
            if ($expense->getOriginal('cancelled_at') !== null || array_diff(array_keys($expense->getDirty()), ['cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at']) !== []) {
                throw new LogicException('المصروف لا يُعدَّل: يُلغى بسبب.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('المصروف لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'spent_on' => 'immutable_date',
            'method' => SupplierPaymentMethod::class,
            'cancelled_at' => 'immutable_datetime',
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

    /**
     * @return BelongsTo<ExpenseCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * @return BelongsTo<Payroll, $this>
     */
    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** "تحويل 123" / "نقداً من درج وردية سامي": where the money came from, in words. */
    public function methodLabel(): string
    {
        return match ($this->method) {
            SupplierPaymentMethod::DrawerCash => $this->method->label().' '.($this->shift->user->name ?? ''),
            SupplierPaymentMethod::Transfer => $this->method->label().' '.$this->reference,
            default => $this->method->label(),
        };
    }
}
