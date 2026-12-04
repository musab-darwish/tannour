<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\DemoMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Creates and changes staff accounts.
 *
 * The rules that must hold no matter which screen makes the change live
 * here, not in the form:
 *  - only whoever manages users changes accounts (a user's own password
 *    has its own path, changeOwnPassword());
 *  - the bakery is never left without an active owner;
 *  - nobody locks themselves out;
 *  - nobody raises their own privileges or reaches above their own level
 *    (see authorizeChange()).
 *
 * Every change lands in the activity log: field changes through the User
 * model itself, roles, permissions and passwords from here (a model event
 * cannot see pivot tables, and a password value is never written down).
 */
class UserService
{
    /**
     * @param  array{name: string, username: string, phone: ?string, password: string, max_discount_percent: ?string, is_active: bool}  $attributes
     * @param  list<string>  $roles
     * @param  list<string>  $permissions  permissions granted to this user directly
     */
    public function create(array $attributes, array $roles, array $permissions, User $actor): User
    {
        Gate::forUser($actor)->authorize(Permission::ManageUsers->value);
        DemoMode::refuse();

        // User, roles and permissions are saved together or not at all.
        return DB::transaction(function () use ($attributes, $roles, $permissions, $actor): User {
            $this->authorizeChange(null, $roles, $permissions, $actor);

            // The creator knows this password, so it is only good for the first sign-in.
            $user = User::create([...$attributes, 'must_change_password' => true]);
            $user->syncRoles($roles);
            $user->syncPermissions($this->sensitiveOnly($permissions));

            $this->logAccessChange($user, ['roles' => [], 'permissions' => []]);

            return $user;
        });
    }

    /**
     * @param  array{name: string, username: string, phone: ?string, password?: string, max_discount_percent: ?string, is_active: bool}  $attributes
     * @param  list<string>  $roles
     * @param  list<string>  $permissions  permissions granted to this user directly
     */
    public function update(User $user, array $attributes, array $roles, array $permissions, User $actor): User
    {
        Gate::forUser($actor)->authorize(Permission::ManageUsers->value);
        DemoMode::refuse();

        return DB::transaction(function () use ($user, $attributes, $roles, $permissions, $actor): User {
            $willBeActive = $attributes['is_active'];
            $willBeOwner = in_array(DefaultRole::Owner->value, $roles, true);

            $this->authorizeChange($user, $roles, $permissions, $actor);
            $this->ensureNotDeactivatingSelf($user, $actor, $willBeActive);
            $this->ensureAnOwnerRemains($user, $willBeActive && $willBeOwner);

            $passwordChanged = isset($attributes['password']);
            $accessBefore = $user->accessSnapshot();

            // A password reset by someone else is temporary: its owner must replace it.
            if ($passwordChanged && ! $user->is($actor)) {
                $attributes['must_change_password'] = true;
            }

            $user->update($attributes);
            $user->syncRoles($roles);

            // Replace only the sensitive grants; keep any other direct permission the user has.
            $otherGrants = array_diff($this->directPermissions($user), $this->sensitiveNames());
            $user->syncPermissions([...$otherGrants, ...$this->sensitiveOnly($permissions)]);

            $this->logAccessChange($user, $accessBefore);

            if ($passwordChanged) {
                ActivityLog::record(
                    $user->is($actor) ? ActivityDescription::UserPasswordChanged : ActivityDescription::UserPasswordReset,
                    $user,
                );
            }

            return $user;
        });
    }

    /**
     * The user replaces their own password. From here on only they know it.
     */
    public function changeOwnPassword(User $user, string $newPassword): void
    {
        DemoMode::refuse();

        DB::transaction(function () use ($user, $newPassword): void {
            $user->update([
                'password' => $newPassword,
                'must_change_password' => false,
            ]);

            ActivityLog::record(ActivityDescription::UserPasswordChanged, $user);
        });
    }

    public function setActive(User $user, bool $active, User $actor): User
    {
        Gate::forUser($actor)->authorize(Permission::ManageUsers->value);
        DemoMode::refuse();

        return DB::transaction(function () use ($user, $active, $actor): User {
            $this->ensureOwnerAccountsAreOnlyTouchedByOwners($user, $actor);
            $this->ensureAccountIsNotAboveActor($user, $actor);
            $this->ensureNotDeactivatingSelf($user, $actor, $active);
            $this->ensureAnOwnerRemains($user, $active && $user->hasRole(DefaultRole::Owner));

            $user->update(['is_active' => $active]);

            return $user;
        });
    }

    /**
     * Stop privilege escalation by someone who manages users without being
     * an owner. Such a person may run ordinary staff accounts, but:
     *  - may not touch an owner's account, nor hand out the owner role;
     *  - may not touch an account that can do things they cannot (resetting
     *    its password would let them sign in as it);
     *  - may not change their own roles or direct permissions;
     *  - may not grant a permission they do not hold themselves;
     *  - may not grant direct permissions unless they also manage roles.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $permissions
     */
    private function authorizeChange(?User $user, array $roles, array $permissions, User $actor): void
    {
        if ($actor->hasRole(DefaultRole::Owner)) {
            return;
        }

        if ($user) {
            $this->ensureOwnerAccountsAreOnlyTouchedByOwners($user, $actor);
            $this->ensureAccountIsNotAboveActor($user, $actor);
        }

        if (in_array(DefaultRole::Owner->value, $roles, true)) {
            throw ValidationException::withMessages([
                'roles' => 'دور صاحب المخبز لا يمنحه إلا صاحب مخبز.',
            ]);
        }

        $rolesChanged = $this->differs($roles, $user?->getRoleNames()->all() ?? []);
        $permissionsChanged = $this->differs(
            $this->sensitiveOnly($permissions),
            $user ? $this->sensitiveOnly($this->directPermissions($user)) : [],
        );

        if ($user?->is($actor) && ($rolesChanged || $permissionsChanged)) {
            throw ValidationException::withMessages([
                'roles' => 'لا يمكنك تغيير أدوارك أو صلاحياتك أنت.',
            ]);
        }

        if ($permissionsChanged && ! $actor->can(Permission::ManageRoles->value)) {
            throw ValidationException::withMessages([
                'permissions' => 'منح صلاحية منفردة يحتاج صلاحية إدارة الأدوار والصلاحيات.',
            ]);
        }

        $this->ensureActorHoldsWhatIsGranted($user, $roles, $permissions, $actor);
    }

    /**
     * Whatever a change newly gives must already be the actor's to give.
     * Roles the account already has are not "given" by this change.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $permissions
     */
    private function ensureActorHoldsWhatIsGranted(?User $user, array $roles, array $permissions, User $actor): void
    {
        $newRoles = array_diff($roles, $user?->getRoleNames()->all() ?? []);
        $newDirect = array_diff(
            $this->sensitiveOnly($permissions),
            $user ? $this->directPermissions($user) : [],
        );

        $granted = Role::query()
            ->whereIn('name', $newRoles)
            ->with('permissions')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->merge($newDirect)
            ->unique()
            ->all();

        if (array_diff($granted, $actor->getAllPermissions()->pluck('name')->all()) !== []) {
            throw ValidationException::withMessages([
                'roles' => 'لا يمكنك منح صلاحيات لا تملكها أنت.',
            ]);
        }
    }

    private function ensureAccountIsNotAboveActor(User $user, User $actor): void
    {
        if ($user->is($actor) || $actor->hasRole(DefaultRole::Owner)) {
            return;
        }

        $held = $actor->getAllPermissions()->pluck('name')->all();

        if (array_diff($user->getAllPermissions()->pluck('name')->all(), $held) !== []) {
            throw ValidationException::withMessages([
                'roles' => 'لا يمكنك تعديل حساب يملك صلاحيات لا تملكها أنت.',
            ]);
        }
    }

    private function ensureOwnerAccountsAreOnlyTouchedByOwners(User $user, User $actor): void
    {
        if ($user->hasRole(DefaultRole::Owner) && ! $actor->hasRole(DefaultRole::Owner)) {
            throw ValidationException::withMessages([
                'roles' => 'حساب صاحب المخبز لا يعدّله إلا صاحب مخبز.',
            ]);
        }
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

    /**
     * Log the roles and direct permissions that differ from $before.
     *
     * @param  array{roles: list<string>, permissions: list<string>}  $before
     */
    private function logAccessChange(User $user, array $before): void
    {
        // Spatie caches relations; read the stored state afresh.
        $user->unsetRelation('roles')->unsetRelation('permissions');

        $changes = ActivityLog::listChanges($before, $user->accessSnapshot());

        if ($changes !== []) {
            ActivityLog::record(ActivityDescription::UserAccessChanged, $user, $changes);
        }
    }

    /**
     * @return list<string>
     */
    private function directPermissions(User $user): array
    {
        return $user->getDirectPermissions()->pluck('name')->all();
    }

    /**
     * @return list<string>
     */
    private function sensitiveNames(): array
    {
        return array_column(Permission::sensitive(), 'value');
    }

    /**
     * Keep only names that may be granted directly, whatever was passed in.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function sensitiveOnly(array $permissions): array
    {
        return array_values(array_intersect($permissions, $this->sensitiveNames()));
    }

    /**
     * Whether two lists hold different values, ignoring order.
     *
     * @param  list<string>  $new
     * @param  list<string>  $current
     */
    private function differs(array $new, array $current): bool
    {
        sort($new);
        sort($current);

        return $new !== $current;
    }
}
