<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\Permission;
use App\Support\Numbers;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'username', 'phone', 'password', 'must_change_password', 'max_discount_percent', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, LogsActivity;

    /**
     * What the activity log records when a user is created or changed.
     * The password is never among them (not even its hash): a password
     * change is logged as an action of its own, without the value.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Users)
            ->logOnly(['name', 'username', 'phone', 'max_discount_percent', 'is_active', 'must_change_password'])
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['password', 'remember_token', 'updated_at'])
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event): string => match ($event) {
                'created' => ActivityDescription::UserCreated->value,
                default => ActivityDescription::UserUpdated->value,
            });
    }

    /**
     * Where the user starts after signing in: a cashier straight at the
     * counter, a baker straight at the batch form, and whoever sees the
     * bakery's numbers (or does neither) on the home page.
     */
    public function landingRoute(): string
    {
        if (Gate::forUser($this)->allows('viewAll', Invoice::class)) {
            return 'home';
        }

        return match (true) {
            $this->can(Permission::CreateSales->value) => 'sell',
            $this->can(Permission::RecordProduction->value) => 'production.record',
            default => 'home',
        };
    }

    /**
     * Role and direct-permission names, the way the activity log records access.
     *
     * @return array{roles: list<string>, permissions: list<string>}
     */
    public function accessSnapshot(): array
    {
        return [
            'roles' => $this->getRoleNames()->values()->all(),
            'permissions' => $this->getDirectPermissions()->pluck('name')->values()->all(),
        ];
    }

    /**
     * Usernames are case-insensitive: "Sami" and "sami" are the same account,
     * both when it is stored and when someone signs in.
     */
    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    /**
     * Reduce a phone number to its digits, so "059-900 0001", "0599000001"
     * and the same number typed with Arabic digits are stored the same way.
     */
    public static function normalizePhone(string $phone): string
    {
        return Numbers::phoneDigits($phone);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'max_discount_percent' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Always store the username in its normalized form.
     *
     * @return Attribute<string, string>
     */
    protected function username(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => self::normalizeUsername($value),
        );
    }

    /**
     * Always store the phone number in its normalized form (or null when empty).
     *
     * @return Attribute<?string, ?string>
     */
    protected function phone(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => self::normalizePhone($value ?? '') ?: null,
        );
    }
}
