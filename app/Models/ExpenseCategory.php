<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * What an expense was for: rent, electricity... Changed only through
 * ExpenseService; stopped, never deleted. The salaries category belongs to
 * the payroll and is never chosen by hand.
 *
 * @property string $name
 * @property bool $is_payroll
 * @property bool $is_active
 */
#[Fillable(['name', 'is_active'])]
class ExpenseCategory extends Model
{
    use LogsActivity;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_payroll' => false,
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('التصنيف لا يُحذف: أوقفه.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_payroll' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Expenses)
            ->logOnly(['name', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::ExpenseCategoryCreated->value,
                default => ActivityDescription::ExpenseCategoryUpdated->value,
            });
    }

    /**
     * What may be chosen for a new expense: active, and not the payroll's.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function choosable(Builder $query): void
    {
        $query->where('is_active', true)->where('is_payroll', false);
    }

    /**
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
