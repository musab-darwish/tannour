<?php

namespace App\Services;

use App\Enums\DefaultRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and changes staff accounts.
 *
 * The rules that must hold no matter which screen makes the change live
 * here, not in the form: the bakery can never be left without an active
 * owner, and nobody can lock themselves out.
 */
class UserService
{
    /**
     * @param  array{name: string, phone: string, password: string, max_discount_percent: ?string, is_active: bool}  $attributes
     * @param  list<string>  $roles
     */
    public function create(array $attributes, array $roles): User
    {
        // User and roles are saved together or not at all.
        return DB::transaction(function () use ($attributes, $roles): User {
            $user = User::create($attributes);
            $user->syncRoles($roles);

            return $user;
        });
    }

    /**
     * @param  array{name: string, phone: string, password?: string, max_discount_percent: ?string, is_active: bool}  $attributes
     * @param  list<string>  $roles
     */
    public function update(User $user, array $attributes, array $roles, User $actor): User
    {
        return DB::transaction(function () use ($user, $attributes, $roles, $actor): User {
            $willBeActive = $attributes['is_active'];
            $willBeOwner = in_array(DefaultRole::Owner->value, $roles, true);

            $this->ensureNotDeactivatingSelf($user, $actor, $willBeActive);
            $this->ensureAnOwnerRemains($user, $willBeActive && $willBeOwner);

            $user->update($attributes);
            $user->syncRoles($roles);

            return $user;
        });
    }

    public function setActive(User $user, bool $active, User $actor): User
    {
        return DB::transaction(function () use ($user, $active, $actor): User {
            $this->ensureNotDeactivatingSelf($user, $actor, $active);
            $this->ensureAnOwnerRemains($user, $active && $user->hasRole(DefaultRole::Owner));

            $user->update(['is_active' => $active]);

            return $user;
        });
    }

    private function ensureNotDeactivatingSelf(User $user, User $actor, bool $willBeActive): void
    {
        if ($user->is($actor) && ! $willBeActive) {
            throw ValidationException::withMessages([
                'is_active' => 'لا يمكنك إيقاف حسابك أنت.',
            ]);
        }
    }

    /**
     * Refuse a change that would leave no active owner.
     */
    private function ensureAnOwnerRemains(User $user, bool $willBeActiveOwner): void
    {
        $isActiveOwner = $user->is_active && $user->hasRole(DefaultRole::Owner);

        if (! $isActiveOwner || $willBeActiveOwner) {
            return;
        }

        // Lock the owner rows so two simultaneous changes cannot each
        // believe the other owner is still there.
        $otherActiveOwners = User::role(DefaultRole::Owner->value)
            ->where('is_active', true)
            ->whereKeyNot($user->getKey())
            ->lockForUpdate()
            ->count();

        if ($otherActiveOwners === 0) {
            throw ValidationException::withMessages([
                'roles' => 'يجب أن يبقى للمخبز صاحب واحد فعّال على الأقل.',
            ]);
        }
    }
}
