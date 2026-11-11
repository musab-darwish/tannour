<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bread taken from a flour deposit's balance: how much, when, by which
 * employee. No invoice: the fee was paid up front.
 *
 * Written once and never changed or deleted (triggers). `request_token` is
 * unique, so a double click or a resent request cannot hand out the same
 * bread twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flour_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flour_deposit_id')->constrained()->restrictOnDelete();
            $table->decimal('bread_kg', 10, 3);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->timestamps();

            $table->index(['flour_deposit_id', 'created_at']);
        });

        DB::statement('ALTER TABLE flour_withdrawals ADD CONSTRAINT flour_withdrawals_check CHECK (bread_kg > 0)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER flour_withdrawals_no_update BEFORE UPDATE ON flour_withdrawals
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_withdrawals: a withdrawal cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER flour_withdrawals_no_delete BEFORE DELETE ON flour_withdrawals
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_withdrawals: a withdrawal cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flour_withdrawals_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS flour_withdrawals_no_delete');
        Schema::dropIfExists('flour_withdrawals');
    }
};
