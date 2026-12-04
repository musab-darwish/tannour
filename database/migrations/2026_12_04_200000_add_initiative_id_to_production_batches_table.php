<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whose flour a batch was baked from: an initiative's, or (null) the
 * bakery's. Fixed once recorded, like the batch's weights.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_batches', function (Blueprint $table) {
            $table->foreignId('initiative_id')->nullable()->after('product_id')->constrained()->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER production_batches_initiative_fixed BEFORE UPDATE ON production_batches
            FOR EACH ROW
            BEGIN
                IF NOT (NEW.initiative_id <=> OLD.initiative_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batches: whose flour it was cannot change';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS production_batches_initiative_fixed');

        Schema::table('production_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('initiative_id');
        });
    }
};
