<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivering an order issues its invoice (6.3), so each invoice knows the
 * order it came from: `invoices.order_id`. An order may have more than one
 * over time: an invoice cancelled for a wrong weight, then the right one.
 * `orders.invoice_id` stays the current one; the cancelled ones keep their
 * link here, as history.
 *
 * The guards change with it:
 *  - the order an invoice came from is fixed once it is issued, like its
 *    number and amounts, and only an institution invoice comes from one;
 *  - a delivered order is still frozen, with one way back: to ready, with
 *    nothing else changed and no current invoice, and only when the
 *    invoice it had is cancelled. It is then delivered again.
 */
return new class extends Migration
{
    /** What can never change once an invoice is issued (as in create_invoices_table, plus the order). */
    private const array INVOICE_FIXED = [
        'number', 'type', 'customer_id', 'shift_id', 'issued_at', 'issued_by',
        'subtotal', 'discount', 'discount_reason', 'rounding', 'total',
        'due_date', 'issuer', 'request_token', 'created_at',
    ];

    /** What an order can never change (as in create_orders_table). */
    private const array ORDER_FIXED = ['customer_id', 'product_id', 'created_by', 'request_token', 'created_at'];

    /** What a delivered order keeps exactly as it was when it goes back to ready. */
    private const array ORDER_KEPT_ON_REOPEN = ['deliver_at', 'weight_kg', 'unit_price', 'notes', 'cancelled_at', 'cancelled_by', 'cancelled_reason'];

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->after('customer_id')->constrained()->restrictOnDelete();
        });

        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_order_check CHECK (order_id IS NULL OR type = 'institution')");

        $this->invoiceGuard([...self::INVOICE_FIXED, 'order_id']);

        $fixed = $this->changed(self::ORDER_FIXED);
        $kept = $this->changed(self::ORDER_KEPT_ON_REOPEN);

        DB::unprepared('DROP TRIGGER IF EXISTS orders_guard_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER orders_guard_update BEFORE UPDATE ON orders
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'cancelled' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: a cancelled order cannot change';
                END IF;
                IF OLD.status = 'delivered' AND NOT (
                    NEW.status = 'ready'
                    AND NEW.invoice_id IS NULL
                    AND NOT ({$kept})
                    AND (SELECT status FROM invoices WHERE id = OLD.invoice_id) = 'cancelled'
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: a delivered order changes only back to ready, once its invoice is cancelled';
                END IF;
                IF {$fixed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: who and what an order is for cannot change';
                END IF;
            END
            SQL);
    }

    public function down(): void
    {
        $fixed = $this->changed(self::ORDER_FIXED);

        DB::unprepared('DROP TRIGGER IF EXISTS orders_guard_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER orders_guard_update BEFORE UPDATE ON orders
            FOR EACH ROW
            BEGIN
                IF OLD.status IN ('delivered', 'cancelled') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: a delivered or cancelled order cannot change';
                END IF;
                IF {$fixed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: who and what an order is for cannot change';
                END IF;
            END
            SQL);

        $this->invoiceGuard(self::INVOICE_FIXED);

        DB::statement('ALTER TABLE invoices DROP CHECK invoices_order_check');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
        });
    }

    /**
     * @param  list<string>  $fixed
     */
    private function invoiceGuard(array $fixed): void
    {
        $changed = $this->changed($fixed);

        DB::unprepared('DROP TRIGGER IF EXISTS invoices_guard_update');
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
    }

    /**
     * @param  list<string>  $columns
     */
    private function changed(array $columns): string
    {
        return implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", $columns));
    }
};
