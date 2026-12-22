<?php

namespace App\Models;

use App\Enums\PayrollStatus;
use App\Enums\SupplierPaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Money a worker took ahead of his pay, paid back from it in installments.
 * Recorded through AdvanceService; never deleted, and never changed except
 * to be cancelled once (also enforced by database triggers).
 *
 * @property int $worker_id
 * @property string $amount
 * @property int $installments how many pays it comes back over
 * @property CarbonImmutable $given_on
 * @property SupplierPaymentMethod $method where the money came from
 * @property ?int $shift_id the drawer it came out of
 * @property ?string $reference the transfer's number
 * @property ?string $note
 * @property int $recorded_by
 * @property ?CarbonImmutable $cancelled_at
 * @property ?string $cancelled_reason
 */
#[Fillable(['worker_id', 'amount', 'installments', 'given_on', 'method', 'shift_id', 'reference', 'note', 'recorded_by', 'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason'])]
class WorkerAdvance extends Model
{
    protected static function booted(): void
    {
        // Only cancelling, once: nothing else about an advance changes.
        static::updating(function (self $advance): void {
            if ($advance->getOriginal('cancelled_at') !== null || array_diff(array_keys($advance->getDirty()), ['cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at']) !== []) {
                throw new LogicException('السلفة لا تُعدَّل: تُلغى بسبب.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('السلفة لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'installments' => 'integer',
            'given_on' => 'immutable_date',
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
     * What each pay takes back: the amount split evenly, the last one taking
     * what rounding left over (100 over 3: 33.33, 33.33, 33.34).
     *
     * @return list<string>
     */
    public function installmentAmounts(): array
    {
        $each = bcdiv($this->amount, (string) $this->installments, 2);
        $last = bcsub($this->amount, bcmul($each, (string) ($this->installments - 1), 2), 2);

        return [...array_fill(0, $this->installments - 1, $each), $last];
    }

    /**
     * What payroll lines took from it.
     *
     * @return HasMany<PayrollAdvanceDeduction, $this>
     */
    public function payrollDeductions(): HasMany
    {
        return $this->hasMany(PayrollAdvanceDeduction::class);
    }

    /** A payroll that stands (approved, not cancelled) took from it, perhaps nothing. */
    public function inPayroll(): bool
    {
        return $this->payrollDeductions()->whereHas('item.payroll', fn (Builder $payroll) => $payroll->where('status', '!=', PayrollStatus::Cancelled))->exists();
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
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
