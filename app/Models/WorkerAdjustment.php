<?php

namespace App\Models;

use App\Enums\AdjustmentKind;
use App\Enums\PayrollStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use LogicException;

/**
 * A deduction from a worker's pay, or a bonus added to it, applied by the
 * payroll whose period covers its day. Recorded through AdjustmentService;
 * never deleted, and never changed except to be cancelled once (also
 * enforced by database triggers).
 *
 * @property int $worker_id
 * @property AdjustmentKind $kind
 * @property string $amount
 * @property CarbonImmutable $applies_on the day that places it in a payroll
 * @property string $reason
 * @property int $recorded_by
 * @property ?CarbonImmutable $cancelled_at
 * @property ?string $cancelled_reason
 */
#[Fillable(['worker_id', 'kind', 'amount', 'applies_on', 'reason', 'recorded_by', 'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason'])]
class WorkerAdjustment extends Model
{
    protected static function booted(): void
    {
        // Only cancelling, once: nothing else about it changes.
        static::updating(function (self $adjustment): void {
            if ($adjustment->getOriginal('cancelled_at') !== null || array_diff(array_keys($adjustment->getDirty()), ['cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at']) !== []) {
                throw new LogicException('الخصم أو المكافأة لا يُعدَّل: يُلغى بسبب.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('الخصم أو المكافأة لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => AdjustmentKind::class,
            'amount' => 'decimal:2',
            'applies_on' => 'immutable_date',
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
     * The payroll lines that took it in.
     *
     * @return BelongsToMany<PayrollItem, $this>
     */
    public function payrollItems(): BelongsToMany
    {
        return $this->belongsToMany(PayrollItem::class, 'payroll_item_adjustments')->withTimestamps();
    }

    /** Taken in by a payroll that stands (approved, not cancelled). */
    public function inPayroll(): bool
    {
        return $this->payrollItems()->whereHas('payroll', fn (Builder $payroll) => $payroll->where('status', '!=', PayrollStatus::Cancelled))->exists();
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
