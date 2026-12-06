<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money a worker takes ahead of his pay, and pays back from it over a
 * number of installments. It leaves the bakery as an expense does: cash
 * out of a shift's drawer, cash from outside it, or a transfer. It is not
 * an expense: it is owed, and comes back.
 *
 * Never deleted. A wrong one is cancelled once with its reason, and
 * nothing else about it changes.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'worker_id', 'amount', 'installments', 'given_on', 'method', 'shift_id', 'reference', 'note',
        'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('worker_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unsignedTinyInteger('installments');
            $table->date('given_on');
            $table->string('method', 20);
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 60)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['worker_id', 'given_on']);
            $table->index(['shift_id', 'method']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE worker_advances
                ADD CONSTRAINT worker_advances_check CHECK (
                    amount > 0
                    AND installments BETWEEN 1 AND 24
                    AND method IN ('drawer_cash', 'other_cash', 'transfer')
                    AND (method = 'drawer_cash') = (shift_id IS NOT NULL)
                    AND (method <> 'transfer' OR reference IS NOT NULL)
                    AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                    AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
                )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER worker_advances_guard_update BEFORE UPDATE ON worker_advances
            FOR EACH ROW
            BEGIN
                IF OLD.cancelled_at IS NOT NULL OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_advances: an advance cannot change, only be cancelled once';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER worker_advances_no_delete BEFORE DELETE ON worker_advances
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_advances: an advance cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS worker_advances_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS worker_advances_no_delete');
        Schema::dropIfExists('worker_advances');
    }
};
