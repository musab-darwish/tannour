<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which invoices a payment settles, and how much of each.
 *
 * Written with the payment and never changed. The database refuses
 * spreading more than the payment's amount across invoices; that an
 * invoice is not paid beyond its total is held by invoices.paid's CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['payment_id', 'invoice_id']);
            $table->index('invoice_id');
        });

        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_check CHECK (amount > 0)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payment_allocations_within_payment BEFORE INSERT ON payment_allocations
            FOR EACH ROW
            BEGIN
                IF (SELECT COALESCE(SUM(amount), 0) FROM payment_allocations WHERE payment_id = NEW.payment_id) + NEW.amount
                    > (SELECT amount FROM payments WHERE id = NEW.payment_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment_allocations: more than the payment amount';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payment_allocations_no_update BEFORE UPDATE ON payment_allocations
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment_allocations: an allocation cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payment_allocations_no_delete BEFORE DELETE ON payment_allocations
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment_allocations: an allocation cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS payment_allocations_within_payment');
        DB::unprepared('DROP TRIGGER IF EXISTS payment_allocations_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS payment_allocations_no_delete');
        Schema::dropIfExists('payment_allocations');
    }
};
