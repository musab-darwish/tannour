<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\CustomerType;
use App\Enums\SettingKey;
use App\Services\SettingsService;
use App\Support\Numbers;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An individual or an institution. Archived, never deleted.
 *
 * @property CustomerType $type
 * @property ?int $payment_terms_days an institution's own days to pay; null: the bakery's default
 * @property ?string $credit_limit the most an institution may owe, with its open orders; null: no limit
 */
#[Fillable(['type', 'name', 'phone', 'contact_person', 'address', 'notes', 'payment_terms_days', 'credit_limit', 'is_active'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, LogsActivity;

    /**
     * Matches the column default, so a just-created model knows it too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('العميل لا يُحذف: أرشفه.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'payment_terms_days' => 'integer',
            'credit_limit' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Customers)
            ->logOnly(['type', 'name', 'phone', 'contact_person', 'address', 'notes', 'payment_terms_days', 'credit_limit', 'is_active'])
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['updated_at'])
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::CustomerCreated->value,
                default => ActivityDescription::CustomerUpdated->value,
            });
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Individual or institution is fixed by the first invoice: turning an
     * individual into an institution would open debt on sales already made
     * under the "pays in full" rule, and the reverse would hide debts.
     */
    public function hasLockedType(): bool
    {
        return $this->exists && $this->invoices()->exists();
    }

    public function isInstitution(): bool
    {
        return $this->type === CustomerType::Institution;
    }

    /**
     * The days an institution has to pay a delivery: its own, or the
     * bakery's default when it has none. An individual pays on the spot.
     */
    public function paymentTermsDays(): int
    {
        if (! $this->isInstitution()) {
            return 0;
        }

        return $this->payment_terms_days ?? (int) app(SettingsService::class)->get(SettingKey::DefaultPaymentTermsDays);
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
     * Name or phone containing the search text. LIKE wildcards typed by the
     * user (% and _) are matched literally, not as wildcards.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function search(Builder $query, string $text): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        $escape = fn (string $value): string => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
        $digits = Numbers::phoneDigits($text);

        $query->where(function (Builder $query) use ($text, $digits, $escape): void {
            $query->where('name', 'like', '%'.$escape($text).'%');

            if ($digits !== '') {
                $query->orWhere('phone', 'like', '%'.$escape($digits).'%');
            }
        });
    }

    /**
     * Always stored as digits only.
     *
     * @return Attribute<string, string>
     */
    protected function phone(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Numbers::phoneDigits($value),
        );
    }
}
