<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An institution's order: how much bread, when, at what agreed price.
 * Delivering it issues the invoice (6.3); a payment in advance attaches to
 * the order before there is an invoice (6.6).
 *
 * Guarded like the other records:
 *  - never deleted: an order that will not happen is cancelled, with why;
 *  - who it is for, which bread, who took it and its request token never
 *    change: a wrong institution is a cancelled order and a new one;
 *  - delivered or cancelled, it is frozen;
 *  - CHECK keeps each status with what it needs: a delivered order has
 *    its invoice and who delivered it, a cancelled one who and why.
 */
return new class extends Migration
{
    /** What an order can never change. */
    private const array FIXED_COLUMNS = ['customer_id', 'product_id', 'created_by', 'request_token', 'created_at'];

    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->dateTime('deliver_at');
            $table->decimal('weight_kg', 10, 3);
            $table->decimal('unit_price', 12, 2);
            $table->string('notes', 500)->nullable();
            $table->string('status', 20);
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->dateTime('delivered_at')->nullable();
            $table->foreignId('delivered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'deliver_at']);
            $table->index(['customer_id', 'deliver_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE orders
                ADD CONSTRAINT orders_check CHECK (
                    weight_kg > 0 AND unit_price > 0
                    AND status IN ('new', 'preparing', 'ready', 'delivered', 'cancelled')
                    AND (status = 'delivered') = (invoice_id IS NOT NULL)
                    AND (status = 'delivered') = (delivered_at IS NOT NULL)
                    AND (status = 'delivered') = (delivered_by IS NOT NULL)
                    AND (status = 'cancelled') = (cancelled_at IS NOT NULL)
                    AND (status = 'cancelled') = (cancelled_by IS NOT NULL)
                    AND (status = 'cancelled') = (cancelled_reason IS NOT NULL)
                )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER orders_guard_update BEFORE UPDATE ON orders
            FOR EACH ROW
            BEGIN
                IF OLD.status IN ('delivered', 'cancelled') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: a delivered or cancelled order cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: who and what an order is for cannot change';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_no_delete BEFORE DELETE ON orders
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'orders: an order is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS orders_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS orders_no_delete');
        Schema::dropIfExists('orders');
    }
};
