<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The activity log is append-only: a row, once written, is never changed or
 * removed. App\Models\Activity already refuses it, but code can bypass a
 * model (a query builder `delete()`, the package's clean command, a manual
 * SQL session). These triggers make the database itself refuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER activity_log_no_update BEFORE UPDATE ON activity_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_log is append-only: rows cannot be updated'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER activity_log_no_delete BEFORE DELETE ON activity_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_log is append-only: rows cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS activity_log_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS activity_log_no_delete');
    }
};
