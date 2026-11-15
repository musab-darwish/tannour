<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The daily bread count: the monitor weighs what is left of a bread, and
 * it is compared with what should be left according to the records.
 *
 *   expected = opening + produced − sold − withdrawn − delivered − distributed − waste
 *   difference = actual − expected        (negative: bread left unrecorded)
 *
 * A count covers the time since the previous count of that bread, up to the
 * moment it was made, so bread sold after the count belongs to the next
 * one, and a day with no count is covered by the following. Its opening is
 * the previous count's actual. The very first count of a bread is the
 * opening balance: entered once, with nothing to compare.
 *
 * Every part of the sum is kept as it was at the moment of the count, so a
 * count still explains itself if an invoice is cancelled later. One count
 * per bread per working day. A count is final: never changed, never deleted
 * (a wrong one shows up as the opposite difference the next day).
 *
 * delivered (institutions, phase 6) and distributed (initiatives, phase 7)
 * stay zero until those are built.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->date('work_day');
            $table->dateTime('counted_at');
            $table->boolean('is_opening')->default(false);
            $table->decimal('opening_kg', 10, 3);
            $table->decimal('produced_kg', 10, 3)->default(0);
            $table->decimal('sold_kg', 10, 3)->default(0);
            $table->decimal('withdrawn_kg', 10, 3)->default(0);   // net of corrections: may be below zero
            $table->decimal('delivered_kg', 10, 3)->default(0);
            $table->decimal('distributed_kg', 10, 3)->default(0);
            $table->decimal('waste_kg', 10, 3)->default(0);
            $table->string('waste_reason', 300)->nullable();
            $table->decimal('expected_kg', 10, 3);   // may be below zero: more left the shelf than came in
            $table->decimal('actual_kg', 10, 3);
            $table->decimal('difference_kg', 10, 3);
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->timestamps();

            $table->unique(['product_id', 'work_day']);
            $table->index(['product_id', 'counted_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE product_counts
                ADD CONSTRAINT product_counts_check CHECK (
                    opening_kg >= 0 AND produced_kg >= 0 AND sold_kg >= 0
                    AND delivered_kg >= 0 AND distributed_kg >= 0 AND waste_kg >= 0 AND actual_kg >= 0
                    AND (waste_kg = 0 OR waste_reason IS NOT NULL)
                    AND expected_kg = opening_kg + produced_kg - sold_kg - withdrawn_kg - delivered_kg - distributed_kg - waste_kg
                    AND difference_kg = actual_kg - expected_kg
                    AND (NOT is_opening OR (
                        opening_kg = actual_kg AND produced_kg = 0 AND sold_kg = 0 AND withdrawn_kg = 0
                        AND delivered_kg = 0 AND distributed_kg = 0 AND waste_kg = 0
                    ))
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER product_counts_no_update BEFORE UPDATE ON product_counts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'product_counts: a count is final'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER product_counts_no_delete BEFORE DELETE ON product_counts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'product_counts: a count is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS product_counts_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS product_counts_no_delete');
        Schema::dropIfExists('product_counts');
    }
};
