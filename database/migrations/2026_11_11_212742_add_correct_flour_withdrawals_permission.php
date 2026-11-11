<?php

use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Correcting a wrong bread withdrawal: a sensitive permission, granted to
 * nobody by default (the bakery owner passes every check anyway).
 */
return new class extends Migration
{
    public function up(): void
    {
        PermissionModel::findOrCreate(Permission::CorrectFlourWithdrawals->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        PermissionModel::query()->where('name', Permission::CorrectFlourWithdrawals->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
