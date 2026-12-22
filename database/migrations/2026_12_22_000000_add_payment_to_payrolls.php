<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paying an approved payroll: the whole of it at once, as one expense in
 * the payroll category linked to it. A wrong payment is cancelled with its
 * reason (the expense is cancelled), and the payroll is approved again.
 *
 * A payroll now moves from approved to paid or cancelled, and from paid
 * back to approved; nothing else about it changes. Only one standing
 * expense pays a payroll: a generated column holds the payroll while the
 * expense stands, and is unique.
 */
return new class extends Migration
{
    private const array PAYROLL_FIXED = [
        'frequency', 'period_from', 'period_to', 'total_net', 'approved_by', 'approved_at', 'request_token', 'created_at',
    ];

    private const array EXPENSE_FIXED = [
        'expense_category_id', 'amount', 'spent_on', 'method', 'shift_id', 'reference', 'note',
        'initiative_id', 'payroll_id', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dateTime('paid_at')->nullable()->after('request_token');
            $table->foreignId('paid_by')->nullable()->after('paid_at')->constrained('users')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payrolls DROP CHECK payrolls_check');
        DB::statement(<<<'SQL'
            ALTER TABLE payrolls ADD CONSTRAINT payrolls_check CHECK (
                period_to >= period_from
                AND frequency IN ('daily', 'weekly', 'monthly')
                AND status IN ('approved', 'paid', 'cancelled')
                AND total_net >= 0
                AND (status = 'cancelled') = (cancelled_at IS NOT NULL)
                AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
                AND (status = 'paid') = (paid_at IS NOT NULL)
                AND (paid_at IS NULL) = (paid_by IS NULL)
            )
            SQL);

        $changed = $this->changed(self::PAYROLL_FIXED);

        DB::unprepared('DROP TRIGGER IF EXISTS payrolls_guard_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER payrolls_guard_update BEFORE UPDATE ON payrolls
            FOR EACH ROW
            BEGIN
                IF {$changed} OR NOT (
                    (OLD.status = 'approved' AND NEW.status IN ('paid', 'cancelled'))
                    OR (OLD.status = 'paid' AND NEW.status = 'approved')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payrolls: a payroll is only paid, cancelled, or its payment undone';
                END IF;
            END
            SQL);

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('payroll_id')->nullable()->after('initiative_id')->constrained()->restrictOnDelete();
        });

        DB::statement('ALTER TABLE expenses ADD COLUMN paying_payroll_id BIGINT UNSIGNED AS (IF(cancelled_at IS NULL, payroll_id, NULL)) STORED');
        DB::statement('ALTER TABLE expenses ADD UNIQUE INDEX expenses_paying_payroll_unique (paying_payroll_id)');

        DB::unprepared('DROP TRIGGER IF EXISTS expenses_guard_update');
        $this->expenseGuard(self::EXPENSE_FIXED);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS expenses_guard_update');
        DB::statement('ALTER TABLE expenses DROP INDEX expenses_paying_payroll_unique');
        DB::statement('ALTER TABLE expenses DROP COLUMN paying_payroll_id');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payroll_id');
        });

        $this->expenseGuard(array_values(array_diff(self::EXPENSE_FIXED, ['payroll_id'])));

        DB::unprepared('DROP TRIGGER IF EXISTS payrolls_guard_update');
        $changed = $this->changed(self::PAYROLL_FIXED);
        DB::unprepared(<<<SQL
            CREATE TRIGGER payrolls_guard_update BEFORE UPDATE ON payrolls
            FOR EACH ROW
            BEGIN
                IF OLD.status <> 'approved' OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payrolls: a payroll cannot change, only be cancelled once';
                END IF;
            END
            SQL);

        DB::statement('ALTER TABLE payrolls DROP CHECK payrolls_check');
        DB::statement(<<<'SQL'
            ALTER TABLE payrolls ADD CONSTRAINT payrolls_check CHECK (
                period_to >= period_from
                AND frequency IN ('daily', 'weekly', 'monthly')
                AND status IN ('approved', 'cancelled')
                AND total_net >= 0
                AND (status = 'cancelled') = (cancelled_at IS NOT NULL)
                AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
            )
            SQL);

        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn('paid_at');
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function changed(array $columns): string
    {
        return implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", $columns));
    }

    /**
     * @param  list<string>  $fixed
     */
    private function expenseGuard(array $fixed): void
    {
        $changed = $this->changed($fixed);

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
};
