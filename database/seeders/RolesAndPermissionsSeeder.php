<?php

namespace Database\Seeders;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the permission catalog and the default roles.
 *
 * Safe to run again at any time (also in production, after a deploy that
 * adds permissions): it only adds what is missing. A role that already
 * exists keeps the permissions the owner has chosen for it.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Spatie caches permissions; start from a clean cache.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permission::cases() as $permission) {
            PermissionModel::findOrCreate($permission->value);
        }

        // Spatie normally refreshes its cache through model events, but
        // DatabaseSeeder runs with events off (WithoutModelEvents). Clear the
        // cache by hand so the roles below can see the new permissions.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (DefaultRole::cases() as $defaultRole) {
            $role = Role::findOrCreate($defaultRole->value);

            if ($role->wasRecentlyCreated || $defaultRole === DefaultRole::Owner) {
                $role->syncPermissions($defaultRole->permissions());
            }
        }
    }
}
