<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'username', 'phone', 'password', 'must_change_password', 'max_discount_percent', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles;

    /**
     * Usernames are case-insensitive: "Sami" and "sami" are the same account,
     * both when it is stored and when someone signs in.
     */
    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    /**
     * Reduce a phone number to its digits, so "059-900 0001" and "0599000001"
     * are stored the same way.
     */
    public static function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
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
