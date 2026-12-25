<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who took an institution's bread, when it is known as it is handed over
 * (someone from the institution came for it): printed on its invoice, so a
 * delivery the institution later denies has a name behind it. Left empty
 * when the bakery's driver takes it: the printed invoice then has a line to
 * write the name and sign by hand.
 *
 * Only on an institution's invoice, and fixed once issued like the rest of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('recipient_name', 120)->nullable()->after('order_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE invoices ADD CONSTRAINT invoices_recipient_check CHECK (
                recipient_name IS NULL OR type = 'institution'
            )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoices_recipient_fixed BEFORE UPDATE ON invoices
            FOR EACH ROW
            BEGIN
                IF NOT (NEW.recipient_name <=> OLD.recipient_name) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: the recipient cannot change';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invoices_recipient_fixed');
        DB::statement('ALTER TABLE invoices DROP CHECK invoices_recipient_check');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('recipient_name');
        });
    }
};
