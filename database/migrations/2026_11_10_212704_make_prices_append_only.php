<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A saved price is never changed or removed (see the spec): a mistake is
 * corrected by adding a new price. App\Models\Price refuses it in code;
 * these triggers make the database refuse it for every other path.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER prices_no_update BEFORE UPDATE ON prices
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prices are append-only: rows cannot be updated'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER prices_no_delete BEFORE DELETE ON prices
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prices are append-only: rows cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS prices_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS prices_no_delete');
    }
};
