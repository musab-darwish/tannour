<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One line per worker per working day: present, half a day, on leave or
 * absent, with the hours for those paid by the hour. A day with no line
 * was not recorded, and the payroll says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->date('work_day');
            $table->string('status', 10);
            $table->decimal('hours', 4, 2)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['worker_id', 'work_day']);
            $table->index('work_day');
        });

        DB::statement("ALTER TABLE attendances ADD CONSTRAINT attendances_check CHECK (status IN ('present', 'half_day', 'leave', 'absent') AND (hours IS NULL OR (hours > 0 AND hours <= 24)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};
