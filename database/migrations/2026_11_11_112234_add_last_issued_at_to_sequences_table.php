<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a sequence last handed out a number. Empty means it never has, and
 * only then may its starting number be set (app:start-invoice-numbers):
 * moving a counter that is already in use would leave a gap or repeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sequences', function (Blueprint $table) {
            $table->dateTime('last_issued_at')->nullable()->after('next_value');
        });
    }

    public function down(): void
    {
        Schema::table('sequences', function (Blueprint $table) {
            $table->dropColumn('last_issued_at');
        });
    }
};
