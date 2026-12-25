<?php

use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * The most an institution may owe the bakery: what it owes on its invoices,
 * with the orders it has open, less the money it has paid ahead. A new
 * order beyond it is refused. Empty means no limit, as before.
 *
 * Only an institution has one (an individual never owes), and only whoever
 * may set debt limits sets it: a sensitive permission, granted to nobody
 * by default, since the bakery owner passes every check anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('credit_limit', 12, 2)->nullable()->after('payment_terms_days');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE customers
                ADD CONSTRAINT customers_credit_limit_check CHECK (
                    credit_limit IS NULL
                    OR (type = 'institution' AND credit_limit >= 0)
                )
            SQL);

        PermissionModel::findOrCreate(Permission::SetCreditLimits->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE customers DROP CHECK customers_credit_limit_check');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });

        PermissionModel::query()->where('name', Permission::SetCreditLimits->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
