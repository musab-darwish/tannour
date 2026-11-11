<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What closing a shift records, besides the count:
 *  - cash_left: what stays in the drawer for the next shift once the
 *    takings are handed over. The next opening is compared with it;
 *  - closed_by: the cashier, or a manager closing a colleague's forgotten
 *    shift, who then has to give a reason (close_note).
 *
 * The database guards a closed shift like an invoice: its closing figures
 * are consistent (difference = counted − expected, all-or-nothing), and
 * once closed it never changes; no shift is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->decimal('cash_left', 12, 2)->nullable()->after('difference');
            $table->foreignId('closed_by')->nullable()->after('cash_left')->constrained('users')->restrictOnDelete();
            $table->string('close_note', 500)->nullable()->after('closed_by');
        });

        // Shifts closed before these columns existed (development data only):
        // everything counted stayed in the drawer, closed by their own cashier.
        DB::table('shifts')->whereNotNull('closed_at')->whereNull('cash_left')->update([
            'cash_left' => DB::raw('counted_cash'),
            'closed_by' => DB::raw('user_id'),
        ]);

        DB::statement(<<<'SQL'
            ALTER TABLE shifts
                ADD CONSTRAINT shifts_amounts_check CHECK (opening_cash >= 0 AND counted_cash >= 0 AND cash_left >= 0 AND cash_left <= counted_cash),
                ADD CONSTRAINT shifts_closing_check CHECK (
                    (closed_at IS NULL AND counted_cash IS NULL AND expected_cash IS NULL AND difference IS NULL AND cash_left IS NULL AND closed_by IS NULL)
                    OR (closed_at IS NOT NULL AND counted_cash IS NOT NULL AND expected_cash IS NOT NULL AND cash_left IS NOT NULL AND closed_by IS NOT NULL
                        AND difference = counted_cash - expected_cash)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER shifts_closed_is_final BEFORE UPDATE ON shifts
            FOR EACH ROW
            BEGIN
                IF OLD.closed_at IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'shifts: a closed shift cannot change';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER shifts_no_delete BEFORE DELETE ON shifts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'shifts: a shift is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS shifts_closed_is_final');
        DB::unprepared('DROP TRIGGER IF EXISTS shifts_no_delete');
        DB::statement('ALTER TABLE shifts DROP CONSTRAINT shifts_amounts_check, DROP CONSTRAINT shifts_closing_check');

        Schema::table('shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['cash_left', 'close_note']);
        });
    }
};
