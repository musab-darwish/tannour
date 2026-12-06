<?php

namespace App\Models;

use App\Enums\SupplierPaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Money spent that is not a purchase of materials. Recorded through
 * ExpenseService; never changed or deleted (also enforced by database
 * triggers).
 *
 * @property int $expense_category_id
 * @property string $amount
 * @property CarbonImmutable $spent_on
 * @property SupplierPaymentMethod $method where the money came from
 * @property ?int $shift_id the drawer it came out of
 * @property ?string $reference the transfer's number
 * @property ?string $note
 * @property int $recorded_by
 */
#[Fillable(['expense_category_id', 'amount', 'spent_on', 'method', 'shift_id', 'reference', 'note', 'recorded_by', 'request_token'])]
class Expense extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('المصروف لا يُعدَّل.'));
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
        ];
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
