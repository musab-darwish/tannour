<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock counts: someone counts what is really in the store, the system
 * compares it with what its movements say, and the owner approves the
 * adjustments (part 4.10).
 *
 * Each line keeps the recorded balance at the moment its real quantity was
 * entered: the bakery keeps working while it counts, and a movement after
 * that moment is real, so the difference is taken at the count's moment.
 *
 * One count open at a time (a draft or one waiting for approval), so no
 * material is adjusted twice; the database holds that with a unique index
 * on a column that is set only while the count is open. Once sent for
 * approval, its lines no longer change; a count is never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20);
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('decision_note', 500)->nullable();
            // 1 while open, NULL otherwise: unique, so only one count is open at a time.
            $table->boolean('is_open')->nullable()->storedAs("IF(status IN ('draft', 'submitted'), 1, NULL)")->unique();
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE stock_counts
                ADD CONSTRAINT stock_counts_check CHECK (
                    status IN ('draft', 'submitted', 'approved', 'rejected', 'cancelled')
                    AND (status = 'draft' OR status = 'cancelled' OR (submitted_at IS NOT NULL AND submitted_by IS NOT NULL))
                    AND (status NOT IN ('approved', 'rejected', 'cancelled') OR (decided_at IS NOT NULL AND decided_by IS NOT NULL))
                    AND (status NOT IN ('rejected', 'cancelled') OR decision_note IS NOT NULL)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_counts_guard_update BEFORE UPDATE ON stock_counts
            FOR EACH ROW
            BEGIN
                IF OLD.status IN ('approved', 'rejected', 'cancelled') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_counts: a finished count cannot change';
                END IF;
                IF NOT (NEW.started_by <=> OLD.started_by) OR NOT (NEW.created_at <=> OLD.created_at) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_counts: who started it and when never change';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_counts_no_delete BEFORE DELETE ON stock_counts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_counts: a count is never deleted'
            SQL);

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->decimal('actual_qty', 10, 3)->nullable();
            $table->decimal('system_qty', 10, 3)->nullable();
            $table->dateTime('counted_at')->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['stock_count_id', 'material_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE stock_count_items
                ADD CONSTRAINT stock_count_items_check CHECK (
                    (actual_qty IS NULL) = (counted_at IS NULL)
                    AND (actual_qty IS NULL) = (system_qty IS NULL)
                    AND (actual_qty IS NULL) = (counted_by IS NULL)
                    AND (actual_qty IS NULL OR actual_qty >= 0)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_count_items_guard_update BEFORE UPDATE ON stock_count_items
            FOR EACH ROW
            BEGIN
                IF (SELECT status FROM stock_counts WHERE id = OLD.stock_count_id) <> 'draft' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_count_items: only a draft count changes';
                END IF;
                IF NOT (NEW.stock_count_id <=> OLD.stock_count_id) OR NOT (NEW.material_id <=> OLD.material_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_count_items: a line stays with its count and material';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER stock_count_items_no_delete BEFORE DELETE ON stock_count_items
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_count_items: a line is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS stock_count_items_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS stock_count_items_no_delete');
        Schema::dropIfExists('stock_count_items');

        DB::unprepared('DROP TRIGGER IF EXISTS stock_counts_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS stock_counts_no_delete');
        Schema::dropIfExists('stock_counts');
    }
};
