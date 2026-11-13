<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Baking: each batch says how much flour went into the oven, what other
 * materials with it, how much good bread came out and how much was spoiled
 * in baking. Recording it takes the flour and the materials out of stock.
 *
 * The flour-to-bread ratio of that moment is kept with it, so the expected
 * bread (flour × ratio) stays what it was if the setting changes later.
 *
 * The production manager records; the monitor confirms or rejects (5.3).
 * Guarded like the other records: never deleted, what was recorded never
 * rewritten, frozen once decided. Its material lines never change.
 */
return new class extends Migration
{
    /** What a recorded batch can never change. */
    private const array FIXED_COLUMNS = [
        'product_id', 'flour_kg', 'bread_kg', 'waste_kg', 'bread_ratio', 'produced_at', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('production_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('flour_kg', 10, 3);
            $table->decimal('bread_kg', 10, 3);
            $table->decimal('waste_kg', 10, 3)->default(0);
            $table->decimal('bread_ratio', 6, 3);
            $table->dateTime('produced_at');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20);
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('decision_note', 500)->nullable();
            $table->string('request_token', 36)->nullable()->unique();
            $table->timestamps();

            $table->index(['produced_at', 'status']);
            $table->index(['status', 'produced_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE production_batches
                ADD CONSTRAINT production_batches_check CHECK (
                    flour_kg > 0 AND bread_kg >= 0 AND waste_kg >= 0 AND bread_ratio > 0
                    AND status IN ('pending', 'verified', 'rejected', 'cancelled')
                    AND (status = 'pending') = (decided_at IS NULL)
                    AND (status = 'pending') = (decided_by IS NULL)
                    AND (status NOT IN ('rejected', 'cancelled') OR decision_note IS NOT NULL)
                )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER production_batches_guard_update BEFORE UPDATE ON production_batches
            FOR EACH ROW
            BEGIN
                IF OLD.status <> 'pending' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batches: a decided batch cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batches: a recorded batch cannot be rewritten';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER production_batches_no_delete BEFORE DELETE ON production_batches
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batches: a batch is never deleted'
            SQL);

        Schema::create('production_batch_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 10, 3);
            $table->timestamps();

            // Named by hand: the generated name is over MariaDB's 64 characters.
            $table->unique(['production_batch_id', 'material_id'], 'batch_materials_batch_material_unique');
        });

        DB::statement('ALTER TABLE production_batch_materials ADD CONSTRAINT production_batch_materials_check CHECK (quantity > 0)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER production_batch_materials_no_update BEFORE UPDATE ON production_batch_materials
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batch_materials: a line cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER production_batch_materials_no_delete BEFORE DELETE ON production_batch_materials
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'production_batch_materials: a line cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS production_batch_materials_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS production_batch_materials_no_delete');
        Schema::dropIfExists('production_batch_materials');

        DB::unprepared('DROP TRIGGER IF EXISTS production_batches_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS production_batches_no_delete');
        Schema::dropIfExists('production_batches');
    }
};
