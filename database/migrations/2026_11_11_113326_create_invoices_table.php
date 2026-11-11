<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoices: one numbering series for direct sales, institutions and the
 * flour service.
 *
 * An invoice is a financial record, so the database guards it as well as
 * the code does:
 *  - CHECK constraints keep its amounts consistent (total = subtotal −
 *    discount + rounding, nothing negative, never paid beyond its total,
 *    cancelled exactly when it has a cancellation time);
 *  - triggers refuse deleting it, changing what it says once issued
 *    (number, customer, amounts, the bakery details printed on it...), and
 *    any change at all once cancelled. Only its payment state and its
 *    cancellation may change.
 *
 * `issuer` keeps the bakery's name, address and phone as they were when
 * it was issued, so a reprint years later shows what the customer got.
 * `request_token` is unique per sale request, so a double click or a
 * resent request cannot save the same sale twice (part 2.6).
 */
return new class extends Migration
{
    /** What can never change once an invoice is issued. */
    private const array FIXED_COLUMNS = [
        'number', 'type', 'customer_id', 'shift_id', 'issued_at', 'issued_by',
        'subtotal', 'discount', 'discount_reason', 'rounding', 'total',
        'due_date', 'issuer', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('number')->unique();
            $table->string('type', 20);
            $table->string('status', 20);
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('issued_at');
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->string('discount_reason', 200)->nullable();
            $table->decimal('rounding', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->decimal('paid', 12, 2)->default(0);
            $table->date('due_date')->nullable();
            $table->json('issuer');
            $table->string('request_token', 36)->nullable()->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['type', 'issued_at']);
            $table->index(['customer_id', 'issued_at']);
            $table->index(['status', 'issued_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE invoices
                ADD CONSTRAINT invoices_amounts_check CHECK (
                    subtotal >= 0 AND discount >= 0 AND discount <= subtotal
                    AND total >= 0 AND paid >= 0 AND paid <= total
                ),
                ADD CONSTRAINT invoices_total_check CHECK (total = subtotal - discount + rounding),
                ADD CONSTRAINT invoices_cancellation_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
            SQL);

        $changed = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_COLUMNS,
        ));

        DB::unprepared(<<<SQL
            CREATE TRIGGER invoices_guard_update BEFORE UPDATE ON invoices
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'cancelled' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: a cancelled invoice cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: an issued invoice cannot be rewritten';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoices_no_delete BEFORE DELETE ON invoices
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices: an invoice is cancelled, never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invoices_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS invoices_no_delete');
        Schema::dropIfExists('invoices');
    }
};
