<?php

namespace App\Models;

use App\Enums\WageType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A worker's wage from a day on. Never changed or deleted (also enforced
 * by database triggers): a raise, or a mistake fixed, is a new row.
 *
 * @property int $worker_id
 * @property WageType $type
 * @property string $amount
 * @property CarbonImmutable $starts_on
 * @property int $created_by
 * @property CarbonImmutable $created_at
 */
#[Fillable(['worker_id', 'type', 'amount', 'starts_on', 'created_by'])]
class WorkerWage extends Model
{
    public const null UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('الأجر المحفوظ لا يُعدَّل: حدّد أجراً جديداً.'));
        static::deleting(fn (): never => throw new LogicException('الأجر المحفوظ لا يُحذف: حدّد أجراً جديداً.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WageType::class,
            'amount' => 'decimal:2',
            'starts_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** "50.00 ₪ لليوم". */
    public function label(): string
    {
        return Money::display($this->amount).' '.$this->type->per();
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
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
