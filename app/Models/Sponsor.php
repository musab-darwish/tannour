<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use Database\Factories\SponsorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Someone who supports the bakery with flour, fuel or money. Changed only
 * through InitiativeService; never deleted.
 *
 * @property string $name
 * @property ?string $contact who to speak to, and how: free text
 */
#[Fillable(['name', 'contact'])]
class Sponsor extends Model
{
    /** @use HasFactory<SponsorFactory> */
    use HasFactory, LogsActivity;

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('الجهة الداعمة لا تُحذف.'));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Initiatives)
            ->logOnly(['name', 'contact'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::SponsorCreated->value,
                default => ActivityDescription::SponsorUpdated->value,
            });
    }

    /**
     * @return HasMany<Initiative, $this>
     */
    public function initiatives(): HasMany
    {
        return $this->hasMany(Initiative::class);
    }
}
