<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An expense may be paid from an initiative's money, and a wrong one is
 * cancelled with its reason, never deleted. The database now lets an
 * expense be cancelled once, and nothing else about it change.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'expense_category_id', 'amount', 'spent_on', 'method', 'shift_id', 'reference', 'note',
        'initiative_id', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('initiative_id')->nullable()->after('note')->constrained()->restrictOnDelete();
            $table->dateTime('cancelled_at')->nullable()->after('request_token');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable()->after('cancelled_by');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE expenses ADD CONSTRAINT expenses_cancel_check CHECK (
                (cancelled_at IS NULL) = (cancelled_by IS NULL)
                AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
            )
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS expenses_no_update');

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER expenses_guard_update BEFORE UPDATE ON expenses
            FOR EACH ROW
            BEGIN
                IF OLD.cancelled_at IS NOT NULL OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses: an expense cannot change, only be cancelled once';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS expenses_guard_update');
        DB::statement('ALTER TABLE expenses DROP CHECK expenses_cancel_check');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('initiative_id');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn('cancelled_at', 'cancelled_reason');
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER expenses_no_update BEFORE UPDATE ON expenses
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses: an expense cannot change'
            SQL);
    }
};
