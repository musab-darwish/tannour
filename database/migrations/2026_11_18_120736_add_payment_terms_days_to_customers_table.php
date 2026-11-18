<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How many days an institution has to pay an invoice, from the day the
 * bread is delivered: its invoice's due date is delivery + these days.
 * Empty means the bakery's default (a setting, 30 days to start with);
 * zero means due on the day.
 *
 * Only an institution has one: an individual always pays in full on the
 * spot, and the database holds to that too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedSmallInteger('payment_terms_days')->nullable()->after('notes');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE customers
                ADD CONSTRAINT customers_payment_terms_check CHECK (
                    payment_terms_days IS NULL
                    OR (type = 'institution' AND payment_terms_days <= 365)
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE customers DROP CHECK customers_payment_terms_check');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('payment_terms_days');
        });
    }
};
