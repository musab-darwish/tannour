<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bread balance right after each withdrawal, kept with it, so a
 * withdrawal slip printed again later still says what was left at that
 * moment. Set when the withdrawal is recorded (rows are never updated).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flour_withdrawals', function (Blueprint $table) {
            $table->decimal('remaining_after', 10, 3)->nullable()->after('bread_kg');
        });

        // Withdrawals made before this column (development data only): work
        // it out, in order, from what was owed. Corrections came after them.
        DB::unprepared('DROP TRIGGER IF EXISTS flour_withdrawals_no_update');

        try {
            foreach (DB::table('flour_deposits')->whereNotNull('bread_kg_entitled')->get(['id', 'bread_kg_entitled']) as $deposit) {
                $remaining = (string) $deposit->bread_kg_entitled;

                foreach (DB::table('flour_withdrawals')->where('flour_deposit_id', $deposit->id)->orderBy('id')->get(['id', 'bread_kg']) as $withdrawal) {
                    $remaining = bcsub($remaining, (string) $withdrawal->bread_kg, 3);
                    DB::table('flour_withdrawals')->where('id', $withdrawal->id)->update(['remaining_after' => $remaining]);
                }
            }
        } finally {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER flour_withdrawals_no_update BEFORE UPDATE ON flour_withdrawals
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_withdrawals: a withdrawal cannot change'
                SQL);
        }
    }

    public function down(): void
    {
        Schema::table('flour_withdrawals', function (Blueprint $table) {
            $table->dropColumn('remaining_after');
        });
    }
};
