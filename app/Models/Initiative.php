<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\InitiativeDistribution;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Database\Factories\InitiativeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One support from one sponsor. Changed only through InitiativeService;
 * never deleted: it ends on its last day, or stays open without one.
 *
 * @property int $sponsor_id
 * @property string $name
 * @property CarbonImmutable $starts_on
 * @property ?CarbonImmutable $ends_on its last day, included
 * @property InitiativeDistribution $distribution
 * @property ?string $subsidized_price the kilo's, when its bread is sold
 * @property ?string $per_person_limit_kg what one person may buy in a day; null: no limit
 */
#[Fillable(['sponsor_id', 'name', 'starts_on', 'ends_on', 'distribution', 'subsidized_price', 'per_person_limit_kg'])]
class Initiative extends Model
{
    /** @use HasFactory<InitiativeFactory> */
    use HasFactory, LogsActivity;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('المبادرة لا تُحذف: حدّد تاريخ انتهائها.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'distribution' => InitiativeDistribution::class,
            'subsidized_price' => 'decimal:2',
            'per_person_limit_kg' => 'decimal:3',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Initiatives)
            ->logOnly(['sponsor.name', 'name', 'starts_on', 'ends_on', 'distribution', 'subsidized_price', 'per_person_limit_kg'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::InitiativeCreated->value,
                default => ActivityDescription::InitiativeUpdated->value,
            });
    }

    /**
     * @return BelongsTo<Sponsor, $this>
     */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public function hasStarted(): bool
    {
        return $this->starts_on->lte(WorkDay::today());
    }

    public function hasEnded(): bool
    {
        return $this->ends_on !== null && $this->ends_on->lt(WorkDay::today());
    }
}
