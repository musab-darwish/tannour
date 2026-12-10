<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What one payroll line took from one advance: the installment due, and
 * what the pay could take of it (perhaps nothing, when the pay was too
 * small; the payroll still counts). Never changed or deleted.
 *
 * @property int $payroll_item_id
 * @property int $worker_advance_id
 * @property string $due
 * @property string $amount
 */
#[Fillable(['payroll_item_id', 'worker_advance_id', 'due', 'amount'])]
class PayrollAdvanceDeduction extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('خصم السلفة في المسير لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('خصم السلفة في المسير لا يُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<PayrollItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollItem::class, 'payroll_item_id');
    }

    /**
     * @return BelongsTo<WorkerAdvance, $this>
     */
    public function advance(): BelongsTo
    {
        return $this->belongsTo(WorkerAdvance::class, 'worker_advance_id');
    }
}
