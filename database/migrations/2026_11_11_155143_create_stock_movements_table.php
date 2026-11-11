<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every quantity of a material that came in or went out, with what caused
 * it (`source`: a flour deposit, later a purchase, a production batch...).
 * A balance is the sum of these, so the movements are the stock's history
 * and are never changed or deleted (triggers); a mistake is corrected with
 * a movement the other way.
 *
 * initiative_id (flour from an initiative) joins in phase 7.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('direction', 3);
            $table->decimal('quantity', 10, 3);
            $table->string('type', 30);
            $table->nullableMorphs('source');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->index(['material_id', 'direction']);
            $table->index(['material_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
                ADD CONSTRAINT stock_movements_check CHECK (quantity > 0 AND direction IN ('in', 'out'))
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements: a movement cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements: a movement cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS stock_movements_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS stock_movements_no_delete');
        Schema::dropIfExists('stock_movements');
    }
};
