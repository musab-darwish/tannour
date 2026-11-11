<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash put into or taken out of a shift's drawer that is not a sale or a
 * refund: the owner collects takings mid-day ("out"), or tops up the
 * change ("in"). Without them a shift that handed cash over would close
 * with a false shortage.
 *
 * Written once and never changed or deleted (triggers); a mistake is
 * corrected with a movement the other way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drawer_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->string('direction', 3);
            $table->decimal('amount', 12, 2);
            $table->string('note', 200);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['shift_id', 'direction']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE drawer_movements
                ADD CONSTRAINT drawer_movements_check CHECK (amount > 0 AND direction IN ('in', 'out'))
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER drawer_movements_no_update BEFORE UPDATE ON drawer_movements
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'drawer_movements: a movement cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER drawer_movements_no_delete BEFORE DELETE ON drawer_movements
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'drawer_movements: a movement cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS drawer_movements_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS drawer_movements_no_delete');
        Schema::dropIfExists('drawer_movements');
    }
};
