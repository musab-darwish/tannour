<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale written in the paper book while the internet was down, entered
 * once it came back: the number of its page in the book. Such an invoice
 * is issued at the moment of the sale, not of its entry, so it lands in
 * its shift, its working day and its bread count as it happened.
 *
 * Only an ordinary counter sale in a shift, never an initiative's, and the
 * same page once per shift (entered twice by mistake). Fixed once issued
 * like the rest of the invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('paper_reference', 6)->nullable()->after('initiative_id');
            $table->unique(['shift_id', 'paper_reference']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE invoices ADD CONSTRAINT invoices_paper_check CHECK (
                paper_reference IS NULL
                OR (type = 'direct' AND initiative_id IS NULL AND shift_id IS NOT NULL)
            )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoices_paper_fixed BEFORE UPDATE ON invoices
            FOR EACH ROW
            BEGIN
                IF NOT (NEW.paper_reference <=> OLD.paper_reference) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: the paper page cannot change';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invoices_paper_fixed');
        DB::statement('ALTER TABLE invoices DROP CHECK invoices_paper_check');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['shift_id', 'paper_reference']);
            $table->dropColumn('paper_reference');
        });
    }
};
