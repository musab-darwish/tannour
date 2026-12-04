<?php

use App\Enums\DefaultRole;
use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Whoever supports the bakery (sponsors), and what each support is for
 * (initiatives): from when, how its bread reaches people, and the kilo's
 * subsidized price when it is sold. What arrives, is baked and is given out
 * will point to them, so neither is ever deleted: an initiative ends.
 *
 * "Manage initiatives" starts with the accountant, on a bakery already
 * running too (the owner passes every check anyway).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('contact', 150)->nullable();
            $table->timestamps();
        });

        Schema::create('initiatives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsor_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('distribution', 20);
            $table->decimal('subsidized_price', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['sponsor_id', 'name']);
        });

        // A price exactly when its bread is sold.
        DB::statement(<<<'SQL'
            ALTER TABLE initiatives ADD CONSTRAINT initiatives_check CHECK (
                (ends_on IS NULL OR ends_on >= starts_on)
                AND distribution IN ('free', 'subsidized', 'mixed')
                AND (distribution = 'free') = (subsidized_price IS NULL)
                AND (subsidized_price IS NULL OR subsidized_price > 0)
            )
            SQL);

        PermissionModel::findOrCreate(Permission::ManageInitiatives->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::query()->where('name', DefaultRole::Accountant->value)->first()?->givePermissionTo(Permission::ManageInitiatives->value);
    }

    public function down(): void
    {
        Schema::dropIfExists('initiatives');
        Schema::dropIfExists('sponsors');

        PermissionModel::query()->where('name', Permission::ManageInitiatives->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
