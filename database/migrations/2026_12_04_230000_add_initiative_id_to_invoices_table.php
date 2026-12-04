<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The initiative whose bread was sold at its subsidized price, or null: the
 * bakery's own sale. Only a counter sale, never with a discount, and fixed
 * once issued like the rest of the invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('initiative_id')->nullable()->after('order_id')->constrained()->restrictOnDelete();
        });

        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_initiative_check CHECK (initiative_id IS NULL OR (type = 'direct' AND discount = 0))");

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoices_initiative_fixed BEFORE UPDATE ON invoices
            FOR EACH ROW
            BEGIN
                IF NOT (NEW.initiative_id <=> OLD.initiative_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: whose bread it was cannot change';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invoices_initiative_fixed');
        DB::statement('ALTER TABLE invoices DROP CHECK invoices_initiative_check');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('initiative_id');
        });
    }
};
