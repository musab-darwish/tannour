<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deductions and bonuses: an amount taken off a worker's pay, or added to
 * it, with its reason. No money moves when one is recorded; the payroll
 * whose period covers its day applies it.
 *
 * Never deleted. A wrong one is cancelled once with its reason, and
 * nothing else about it changes.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'worker_id', 'kind', 'amount', 'applies_on', 'reason', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('worker_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->decimal('amount', 12, 2);
            $table->date('applies_on');
            $table->string('reason', 200);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['worker_id', 'applies_on']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE worker_adjustments
                ADD CONSTRAINT worker_adjustments_check CHECK (
                    amount > 0
                    AND kind IN ('deduction', 'bonus')
                    AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                    AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
                )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER worker_adjustments_guard_update BEFORE UPDATE ON worker_adjustments
            FOR EACH ROW
            BEGIN
                IF OLD.cancelled_at IS NOT NULL OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_adjustments: an adjustment cannot change, only be cancelled once';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER worker_adjustments_no_delete BEFORE DELETE ON worker_adjustments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_adjustments: an adjustment cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS worker_adjustments_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS worker_adjustments_no_delete');
        Schema::dropIfExists('worker_adjustments');
    }
};
