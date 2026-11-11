<?php

use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * A permission added after the first install comes with a migration, so a
 * server that only runs `migrate` gets it too (the roles seeder creates the
 * same, idempotently, on a fresh install). Granted to nobody by default:
 * the bakery owner passes every check anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        PermissionModel::findOrCreate(Permission::CloseOthersShifts->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        PermissionModel::query()->where('name', Permission::CloseOthersShifts->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
