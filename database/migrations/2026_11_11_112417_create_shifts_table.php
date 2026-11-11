<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cashier's shift: the cash drawer from opening to closing.
 *
 * Every cash movement will point to the open shift, and the expected cash
 * at closing is computed from those movements (the closing columns are
 * filled in part 2.9).
 *
 * One open shift per user is enforced by the database too: `open_user_id`
 * holds the user only while the shift is open, and is unique. Closed
 * shifts hold NULL there, and NULLs never clash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->dateTime('opened_at');
            $table->decimal('opening_cash', 12, 2);
            $table->dateTime('closed_at')->nullable();
            $table->decimal('counted_cash', 12, 2)->nullable();
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('difference', 12, 2)->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('open_user_id')
                ->nullable()
                ->storedAs('IF(closed_at IS NULL, user_id, NULL)')
                ->unique();

            $table->index(['user_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
