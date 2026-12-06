<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bakery's workers (bakers, dough makers, packers), apart from the
 * people who sign in: they have records, not accounts. Stopped, never
 * deleted: attendance and payrolls will point to them.
 *
 * A wage has a first day, like a price: a raise is a new row, so a period
 * already paid keeps the wage it was paid at. Rows are never changed or
 * removed; for the same first day, the one entered last counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('phone', 20)->nullable();
            $table->string('job', 50);
            $table->date('started_on');
            $table->string('pay_frequency', 10);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE workers ADD CONSTRAINT workers_check CHECK (pay_frequency IN ('daily', 'weekly', 'monthly'))");

        Schema::create('worker_wages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->string('type', 10);
            $table->decimal('amount', 12, 2);
            $table->date('starts_on');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->index(['worker_id', 'starts_on']);
        });

        DB::statement("ALTER TABLE worker_wages ADD CONSTRAINT worker_wages_check CHECK (type IN ('daily', 'weekly', 'monthly', 'hourly') AND amount > 0)");

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER worker_wages_no_update BEFORE UPDATE ON worker_wages
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_wages are append-only: rows cannot be updated'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER worker_wages_no_delete BEFORE DELETE ON worker_wages
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'worker_wages are append-only: rows cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS worker_wages_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS worker_wages_no_delete');
        Schema::dropIfExists('worker_wages');
        Schema::dropIfExists('workers');
    }
};
