<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\PayFrequency;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\WorkerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Someone who works at the bakery without signing in. Changed only
 * through WorkerService; stopped, never deleted.
 *
 * @property string $name
 * @property ?string $phone digits only
 * @property string $job
 * @property CarbonImmutable $started_on
 * @property PayFrequency $pay_frequency
 * @property bool $is_active
 */
#[Fillable(['name', 'phone', 'job', 'started_on', 'pay_frequency', 'is_active'])]
class Worker extends Model
{
    /** @use HasFactory<WorkerFactory> */
    use HasFactory, LogsActivity;

    /**
     * Matches the column's default, so a just-created model knows it too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('العامل لا يُحذف: أوقفه.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_on' => 'immutable_date',
            'pay_frequency' => PayFrequency::class,
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Workers)
            ->logOnly(['name', 'phone', 'job', 'started_on', 'pay_frequency', 'is_active'])
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['updated_at'])
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::WorkerCreated->value,
                default => ActivityDescription::WorkerUpdated->value,
            });
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @return HasMany<WorkerWage, $this>
     */
    public function wages(): HasMany
    {
        return $this->hasMany(WorkerWage::class);
    }

    /**
     * @return HasMany<Attendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * @return HasMany<WorkerAdvance, $this>
     */
    public function advances(): HasMany
    {
        return $this->hasMany(WorkerAdvance::class);
    }

    /**
     * @return HasMany<WorkerAdjustment, $this>
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(WorkerAdjustment::class);
    }

    /** The wage on a day: the latest to start by then; for the same day, the one entered last. */
    public function wageOn(CarbonInterface $day): ?WorkerWage
    {
        // A list of workers loads all their wages at once, instead of a query each.
        if ($this->relationLoaded('wages')) {
            return $this->wages
                ->filter(fn (WorkerWage $wage): bool => $wage->starts_on->toDateString() <= $day->toDateString())
                ->sort(fn (WorkerWage $a, WorkerWage $b): int => [$b->starts_on->toDateString(), $b->id] <=> [$a->starts_on->toDateString(), $a->id])
                ->first();
        }

        return $this->wages()
            ->where('starts_on', '<=', $day->toDateString())
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->first();
    }
}
