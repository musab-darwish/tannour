<?php

namespace App\Models;

use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An approved payroll, frozen as it was approved. Made through
 * PayrollService; never deleted, and never changed except to be cancelled
 * once (also enforced by database triggers).
 *
 * @property PayFrequency $frequency
 * @property CarbonImmutable $period_from
 * @property CarbonImmutable $period_to
 * @property PayrollStatus $status
 * @property string $total_net
 * @property int $approved_by
 * @property CarbonImmutable $approved_at
 * @property ?CarbonImmutable $cancelled_at
 * @property ?string $cancelled_reason
 */
#[Fillable(['frequency', 'period_from', 'period_to', 'status', 'total_net', 'approved_by', 'approved_at', 'request_token', 'cancelled_at', 'cancelled_by', 'cancelled_reason'])]
class Payroll extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $payroll): void {
            // Only an approved payroll is cancelled, once: nothing else about it changes.
            if ($payroll->getOriginal('status') !== PayrollStatus::Approved
                || array_diff(array_keys($payroll->getDirty()), ['status', 'cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at']) !== []) {
                throw new LogicException('المسير المعتمد لا يُعدَّل: يُلغى بسبب.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('المسير لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'frequency' => PayFrequency::class,
            'period_from' => 'immutable_date',
            'period_to' => 'immutable_date',
            'status' => PayrollStatus::class,
            'total_net' => 'decimal:2',
            'approved_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Payrolls that count: approved (and, later, paid), not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->where('status', '!=', PayrollStatus::Cancelled);
    }

    /** "أسبوعي، 5 – 11 ديسمبر 2026": read after "مسير". */
    public function label(): string
    {
        $kind = match ($this->frequency) {
            PayFrequency::Daily => 'يومي',
            PayFrequency::Weekly => 'أسبوعي',
            PayFrequency::Monthly => 'شهري',
        };
        $to = $this->period_to->translatedFormat('j F Y');

        if ($this->period_from->isSameDay($this->period_to)) {
            return $kind.'، '.$to;
        }

        $from = $this->period_from->isSameMonth($this->period_to) ? $this->period_from->format('j') : $this->period_from->translatedFormat('j F');

        return $kind.'، '.$from.' – '.$to;
    }

    /**
     * @return HasMany<PayrollItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === PayrollStatus::Cancelled;
    }
}
