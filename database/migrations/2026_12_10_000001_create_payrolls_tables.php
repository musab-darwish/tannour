<?php

use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * An approved payroll: what each worker was owed for a period, frozen
 * when it was approved and never worked out again. Each line keeps the
 * deductions and bonuses it took in, and what it took from each advance,
 * so the next payroll knows what is still owed.
 *
 * Nothing here is deleted, and a line never changes. A payroll only moves
 * from approved to cancelled, once, with its reason.
 *
 * Approving is its own permission, granted to nobody by default: the
 * bakery owner passes every check anyway.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'frequency', 'period_from', 'period_to', 'total_net', 'approved_by', 'approved_at', 'request_token', 'created_at',
    ];

    private const array APPEND_ONLY = ['payroll_items', 'payroll_item_adjustments', 'payroll_advance_deductions'];

    public function up(): void
    {
        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->string('frequency', 20);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 20);
            $table->decimal('total_net', 12, 2);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at');
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['period_from', 'period_to']);
        });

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

        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('days_present');
            $table->unsignedSmallInteger('days_half');
            $table->unsignedSmallInteger('days_leave');
            $table->unsignedSmallInteger('days_absent');
            $table->unsignedSmallInteger('days_unrecorded');
            $table->decimal('hours', 7, 2);
            $table->decimal('wage', 12, 2);
            $table->decimal('bonuses', 12, 2);
            $table->decimal('deductions', 12, 2);
            $table->decimal('advances', 12, 2);
            $table->decimal('net', 12, 2);
            $table->timestamps();

            $table->unique(['payroll_id', 'worker_id']);
            $table->index('worker_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payroll_items ADD CONSTRAINT payroll_items_check CHECK (
                wage >= 0 AND bonuses >= 0 AND deductions >= 0 AND advances >= 0 AND net >= 0
                AND net = wage + bonuses - deductions - advances
            )
            SQL);

        Schema::create('payroll_item_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_adjustment_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['payroll_item_id', 'worker_adjustment_id'], 'payroll_item_adjustments_unique');
            $table->index('worker_adjustment_id');
        });

        Schema::create('payroll_advance_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_advance_id')->constrained()->restrictOnDelete();
            $table->decimal('due', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['payroll_item_id', 'worker_advance_id'], 'payroll_advance_deductions_unique');
            $table->index('worker_advance_id');
        });

        // A pay too small for an installment still counts the payroll: what it could not take is due next time.
        DB::statement('ALTER TABLE payroll_advance_deductions ADD CONSTRAINT payroll_advance_deductions_check CHECK (due > 0 AND amount >= 0 AND amount <= due)');

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER payrolls_guard_update BEFORE UPDATE ON payrolls
            FOR EACH ROW
            BEGIN
                IF OLD.status <> 'approved' OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payrolls: a payroll cannot change, only be cancelled once';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payrolls_no_delete BEFORE DELETE ON payrolls
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payrolls: a payroll cannot be deleted'
            SQL);

        foreach (self::APPEND_ONLY as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}: cannot change'");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}: cannot be deleted'");
        }

        PermissionModel::findOrCreate(Permission::ApprovePayroll->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
        }

        DB::unprepared('DROP TRIGGER IF EXISTS payrolls_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS payrolls_no_delete');

        Schema::dropIfExists('payroll_advance_deductions');
        Schema::dropIfExists('payroll_item_adjustments');
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payrolls');

        PermissionModel::query()->where('name', Permission::ApprovePayroll->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
