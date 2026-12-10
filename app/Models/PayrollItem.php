<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One worker's line in an approved payroll, frozen. Never changed or
 * deleted (also enforced by database triggers).
 *
 * @property int $payroll_id
 * @property int $worker_id
 * @property int $days_present
 * @property int $days_half
 * @property int $days_leave
 * @property int $days_absent
 * @property int $days_unrecorded
 * @property string $hours
 * @property string $wage
 * @property string $bonuses
 * @property string $deductions
 * @property string $advances
 * @property string $net
 */
#[Fillable(['payroll_id', 'worker_id', 'days_present', 'days_half', 'days_leave', 'days_absent', 'days_unrecorded', 'hours', 'wage', 'bonuses', 'deductions', 'advances', 'net'])]
class PayrollItem extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('سطر المسير المعتمد لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('سطر المسير المعتمد لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hours' => 'decimal:2',
            'wage' => 'decimal:2',
            'bonuses' => 'decimal:2',
            'deductions' => 'decimal:2',
            'advances' => 'decimal:2',
            'net' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Payroll, $this>
     */
    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /**
     * The deductions and bonuses this line took in.
     *
     * @return BelongsToMany<WorkerAdjustment, $this>
     */
    public function adjustments(): BelongsToMany
    {
        return $this->belongsToMany(WorkerAdjustment::class, 'payroll_item_adjustments')->withTimestamps();
    }

    /**
     * What this line took from each advance.
     *
     * @return HasMany<PayrollAdvanceDeduction, $this>
     */
    public function advanceDeductions(): HasMany
    {
        return $this->hasMany(PayrollAdvanceDeduction::class);
    }
}
