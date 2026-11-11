<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money received (or, from part 2.12, given back). Separate from invoices:
 * one payment can settle several invoices, and an invoice can be paid in
 * several payments (payment_allocations links them).
 *
 * Guarded by the database as well as the code:
 *  - a transfer's reference is unique within its transfer method, so the
 *    same transfer cannot be used twice. Payments are never deleted, so a
 *    reference stays taken even when its invoice is cancelled;
 *  - CHECK constraints: a positive amount; cash belongs to a shift and has
 *    no transfer details, a transfer always has both; confirmed exactly
 *    when someone confirmed it;
 *  - triggers: no deletes, and the only change allowed is confirming a
 *    pending transfer.
 *
 * order_id (an institution's order) joins in phase 6 with the orders table.
 */
return new class extends Migration
{
    /** What can never change once a payment is recorded. */
    private const array FIXED_COLUMNS = [
        'kind', 'method', 'amount', 'customer_id', 'shift_id', 'transfer_method_id',
        'reference', 'received_at', 'received_by', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('transfer_method_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 40)->nullable();
            $table->string('status', 20);
            $table->dateTime('received_at');
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['transfer_method_id', 'reference']);
            $table->index(['shift_id', 'method']);
            $table->index(['status', 'received_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payments
                ADD CONSTRAINT payments_amount_check CHECK (amount > 0),
                ADD CONSTRAINT payments_method_check CHECK (
                    (method = 'cash' AND shift_id IS NOT NULL AND transfer_method_id IS NULL AND reference IS NULL)
                    OR (method = 'transfer' AND transfer_method_id IS NOT NULL AND reference IS NOT NULL)
                ),
                ADD CONSTRAINT payments_confirmation_check CHECK (
                    (status = 'confirmed') = (confirmed_at IS NOT NULL AND confirmed_by IS NOT NULL)
                )
            SQL);

        $changed = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_COLUMNS,
        ));

        DB::unprepared(<<<SQL
            CREATE TRIGGER payments_guard_update BEFORE UPDATE ON payments
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'confirmed' OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payments: only confirming a pending payment is allowed';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_no_delete BEFORE DELETE ON payments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payments: a payment is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS payments_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS payments_no_delete');
        Schema::dropIfExists('payments');
    }
};
