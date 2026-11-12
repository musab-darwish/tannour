<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money paid to suppliers, and which purchases each payment settled.
 *
 * A payment is cash out of a shift's drawer (the shift's expected cash goes
 * down with it), cash from outside the drawer (the owner paid from their
 * pocket), or a transfer with its number. It is split over the purchases
 * it settles; a purchase's "paid" is the sum of what was allocated to it.
 *
 * Both are records of money that left: never changed, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 60)->nullable();
            $table->string('note', 200)->nullable();
            $table->dateTime('paid_at');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->nullable()->unique();
            $table->timestamps();

            $table->index(['supplier_id', 'paid_at']);
            $table->index(['shift_id', 'method']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE supplier_payments
                ADD CONSTRAINT supplier_payments_check CHECK (
                    amount > 0
                    AND method IN ('drawer_cash', 'other_cash', 'transfer')
                    AND (method = 'drawer_cash') = (shift_id IS NOT NULL)
                    AND (method <> 'transfer' OR reference IS NOT NULL)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_payments_no_update BEFORE UPDATE ON supplier_payments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_payments: a payment cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_payments_no_delete BEFORE DELETE ON supplier_payments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_payments: a payment cannot be deleted'
            SQL);

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            // Named by hand: the generated name is over MariaDB's 64 characters.
            $table->unique(['supplier_payment_id', 'purchase_id'], 'supplier_allocations_payment_purchase_unique');
            $table->index('purchase_id');
        });

        DB::statement('ALTER TABLE supplier_payment_allocations ADD CONSTRAINT supplier_payment_allocations_check CHECK (amount > 0)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_payment_allocations_no_update BEFORE UPDATE ON supplier_payment_allocations
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_payment_allocations: an allocation cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_payment_allocations_no_delete BEFORE DELETE ON supplier_payment_allocations
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_payment_allocations: an allocation cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS supplier_payment_allocations_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS supplier_payment_allocations_no_delete');
        Schema::dropIfExists('supplier_payment_allocations');

        DB::unprepared('DROP TRIGGER IF EXISTS supplier_payments_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS supplier_payments_no_delete');
        Schema::dropIfExists('supplier_payments');
    }
};
