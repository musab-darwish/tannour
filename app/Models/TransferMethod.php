<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use Database\Factories\TransferMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A bank or app a transfer can arrive through. Deactivated, never deleted:
 * payments keep pointing to it.
 */
#[Fillable(['name', 'account_holder', 'account_number', 'is_active'])]
class TransferMethod extends Model
{
    /** @use HasFactory<TransferMethodFactory> */
    use HasFactory, LogsActivity;

    /**
     * Matches the column's default, so a just-created model knows it too
     * (and the activity log records the true "before" of a later change).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('طريقة التحويل لا تُحذف: أوقفها.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Settings)
            ->logOnly(['name', 'account_holder', 'account_number', 'is_active'])
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['updated_at'])
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::TransferMethodCreated->value,
                default => ActivityDescription::TransferMethodUpdated->value,
            });
    }

    /**
     * Only the methods a cashier may choose from.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
