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
use LogicException;
use Spatie\Permission\Models\Role;

/**
 * Creates and changes roles, for whoever manages roles (checked here).
 *
 * Fixed rules:
 *  - the owner role is never edited or deleted: it always means "everything";
 *  - default roles keep their name (code refers to it) and cannot be deleted,
 *    but their permissions are the owner's to change;
 *  - a role still held by users cannot be deleted;
 *  - someone who is not an owner cannot edit a role they hold themselves,
 *    touch a role that can do more than they can, or put into a role a
 *    permission they do not hold.
 *
 * Every change is written to the activity log with the permissions before and after.
 */
class RoleService
{
    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions, User $actor): Role
    {
        Gate::forUser($actor)->authorize(Permission::ManageRoles->value);
        DemoMode::refuse();

        return DB::transaction(function () use ($name, $permissions, $actor): Role {
            $this->ensureActorHolds($permissions, $actor);

            // Spatie declares create() as returning its Role interface; this project uses its model.
            $role = Role::create(['name' => $name]);

            if (! $role instanceof Role) {
                throw new LogicException('Spatie created a role of an unexpected class.');
            }

            $role->syncPermissions($permissions);

            ActivityLog::record(ActivityDescription::RoleCreated, $role, [
                'attributes' => ['name' => $role->name, 'permissions' => $this->permissionNames($role)],
            ], causer: $actor);

            return $role;
        });
    }

    /**
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions, User $actor): Role
    {
        Gate::forUser($actor)->authorize(Permission::ManageRoles->value);
        DemoMode::refuse();

        return DB::transaction(function () use ($role, $name, $permissions, $actor): Role {
            $this->ensureNotOwnerRole($role);
            $this->ensureActorDoesNotHold($role, $actor);
            $this->ensureActorHolds($this->permissionNames($role), $actor);
            $this->ensureActorHolds($permissions, $actor);

            $before = ['name' => [$role->name], 'permissions' => $this->permissionNames($role)];

            // The stored name of a default role is its key in code; only custom roles are renamed.
            if (! $this->isDefault($role)) {
                $role->update(['name' => $name]);
            }

            $role->syncPermissions($permissions);

            $changes = ActivityLog::listChanges($before, [
                'name' => [$role->name],
                'permissions' => $this->permissionNames($role->load('permissions')),
            ]);

            if ($changes !== []) {
                ActivityLog::record(ActivityDescription::RoleUpdated, $role, $changes, causer: $actor);
            }

            return $role;
        });
    }

    public function delete(Role $role, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::ManageRoles->value);
        DemoMode::refuse();

        DB::transaction(function () use ($role, $actor): void {
            if ($this->isDefault($role)) {
                throw ValidationException::withMessages([
                    'role' => 'الأدوار الجاهزة لا تُحذف.',
                ]);
            }

            if ($role->users()->exists()) {
                throw ValidationException::withMessages([
                    'role' => 'لا يُحذف دور ما زال مستخدمون يحملونه. انزعه عنهم أولاً.',
                ]);
            }

            $snapshot = ['name' => $role->name, 'permissions' => $this->permissionNames($role)];

            $role->delete();

            // The role row is gone; the log keeps what it was.
            ActivityLog::record(ActivityDescription::RoleDeleted, $role, ['old' => $snapshot], causer: $actor);
        });
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->permissions()->pluck('name')->sort()->values()->all();
    }

    public function isDefault(Role $role): bool
    {
        return DefaultRole::tryFrom($role->name) !== null;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function ensureActorHolds(array $permissions, User $actor): void
    {
        if ($actor->hasRole(DefaultRole::Owner)) {
            return;
        }

        if (array_diff($permissions, $actor->getAllPermissions()->pluck('name')->all()) !== []) {
            throw ValidationException::withMessages([
                'role' => 'لا يمكنك التعامل مع صلاحيات لا تملكها أنت.',
            ]);
        }
    }

    private function ensureNotOwnerRole(Role $role): void
    {
        if ($role->name === DefaultRole::Owner->value) {
            throw ValidationException::withMessages([
                'role' => 'دور صاحب المخبز لا يُعدَّل: يملك كل الصلاحيات دائماً.',
            ]);
        }
    }

    private function ensureActorDoesNotHold(Role $role, User $actor): void
    {
        if (! $actor->hasRole(DefaultRole::Owner) && $actor->hasRole($role)) {
            throw ValidationException::withMessages([
                'role' => 'لا يمكنك تعديل دور تحمله أنت.',
            ]);
        }
    }
}
