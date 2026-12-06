<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money spent that is not a purchase of materials: rent, electricity,
 * repairs... Each is cash out of a shift's drawer (the shift's expected
 * cash goes down with it), cash from outside the drawer, or a transfer
 * with its number.
 *
 * The categories come with the common ones. "Salaries" is kept for the
 * payroll, which records its own expense: chosen by hand, a salary would
 * be counted twice.
 *
 * An expense is never deleted, and does not change once recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->boolean('is_payroll')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('expense_categories')->insert(array_map(
            fn (string $name): array => ['name' => $name, 'is_payroll' => $name === 'رواتب', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['إيجار', 'كهرباء', 'ماء', 'غاز ووقود', 'صيانة', 'رواتب', 'أخرى'],
        ));

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('spent_on');
            $table->string('method', 20);
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 60)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->timestamps();

            $table->index(['spent_on', 'expense_category_id']);
            $table->index(['shift_id', 'method']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE expenses
                ADD CONSTRAINT expenses_check CHECK (
                    amount > 0
                    AND method IN ('drawer_cash', 'other_cash', 'transfer')
                    AND (method = 'drawer_cash') = (shift_id IS NOT NULL)
                    AND (method <> 'transfer' OR reference IS NOT NULL)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER expenses_no_update BEFORE UPDATE ON expenses
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses: an expense cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER expenses_no_delete BEFORE DELETE ON expenses
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses: an expense cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS expenses_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS expenses_no_delete');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
