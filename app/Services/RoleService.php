<?php

namespace App\Services;

use App\Enums\DefaultRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Creates and changes roles.
 *
 * Fixed rules:
 *  - the owner role is never edited or deleted: it always means "everything";
 *  - default roles keep their name (code refers to it) and cannot be deleted,
 *    but their permissions are the owner's to change;
 *  - a role still held by users cannot be deleted;
 *  - someone who is not an owner cannot edit a role they hold themselves.
 */
class RoleService
{
    /**
     * @param  list<string>  $permissions
     */
    public function create(string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($name, $permissions): Role {
            $role = Role::create(['name' => $name]);
            $role->syncPermissions($permissions);

            return $role;
        });
    }

    /**
     * @param  list<string>  $permissions
     */
    public function update(Role $role, string $name, array $permissions, User $actor): Role
    {
        return DB::transaction(function () use ($role, $name, $permissions, $actor): Role {
            $this->ensureNotOwnerRole($role);
            $this->ensureActorDoesNotHold($role, $actor);

            // The stored name of a default role is its key in code; only custom roles are renamed.
            if (! $this->isDefault($role)) {
                $role->update(['name' => $name]);
            }

            $role->syncPermissions($permissions);

            return $role;
        });
    }

    public function delete(Role $role): void
    {
        DB::transaction(function () use ($role): void {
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

            $role->delete();
        });
    }

    public function isDefault(Role $role): bool
    {
        return DefaultRole::tryFrom($role->name) !== null;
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
