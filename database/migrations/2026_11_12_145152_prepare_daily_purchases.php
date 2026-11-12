<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cashier's daily purchases: a small buy (a bag of yeast from the shop
 * next door) paid at once, in full, out of their own drawer.
 *
 *  - `is_daily` marks them, so whoever manages purchases can look them
 *    over; it is fixed once recorded, like the rest of a purchase.
 *  - a general supplier, "مشتريات نقدية متفرقة", for what has no supplier
 *    of its own (the cashier picks from the list; they do not add any).
 */
return new class extends Migration
{
    private const string GENERAL_SUPPLIER = 'مشتريات نقدية متفرقة';

    /** What a recorded purchase can never change. */
    private const array FIXED_COLUMNS = [
        'number', 'supplier_id', 'supplier_reference', 'purchased_on', 'total', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->boolean('is_daily')->default(false)->after('status');
        });

        DB::unprepared('DROP TRIGGER IF EXISTS purchases_guard_update');
        DB::unprepared($this->guard([...self::FIXED_COLUMNS, 'is_daily']));

        DB::table('suppliers')->insertOrIgnore([
            'name' => self::GENERAL_SUPPLIER,
            'phone' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS purchases_guard_update');
        DB::unprepared($this->guard(self::FIXED_COLUMNS));

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('is_daily');
        });
        // The general supplier stays: purchases may point to it.
    }

    /**
     * @param  list<string>  $fixed
     */
    private function guard(array $fixed): string
    {
        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", $fixed));

        return <<<SQL
            CREATE TRIGGER purchases_guard_update BEFORE UPDATE ON purchases
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'cancelled' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a cancelled purchase cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a recorded purchase cannot be rewritten';
                END IF;
            END
            SQL;
    }
};
