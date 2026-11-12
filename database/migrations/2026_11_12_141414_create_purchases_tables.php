<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the bakery buys: a purchase (the supplier's bill) and its lines.
 * Recording one brings each line into stock.
 *
 * A line keeps the quantity and the total as written on the supplier's
 * bill, so the purchase adds up to the paper exactly; the price per unit
 * is worked out from them, with four decimals (1000 bags for 45 shekels
 * is 0.045 each), for the weighted average cost.
 *
 * Guarded like an invoice: never deleted (cancelled with a reason), what
 * was bought never rewritten, nothing changing once cancelled. Only its
 * payment status and what was paid move, as payments come (part 4.6).
 */
return new class extends Migration
{
    /** What a recorded purchase can never change. */
    private const array FIXED_COLUMNS = [
        'number', 'supplier_id', 'supplier_reference', 'purchased_on', 'total', 'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('number')->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('supplier_reference', 50)->nullable();
            $table->date('purchased_on');
            $table->decimal('total', 12, 2);
            $table->decimal('paid', 12, 2)->default(0);
            $table->string('status', 20);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->nullable()->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['supplier_id', 'purchased_on']);
            $table->index(['supplier_id', 'supplier_reference']);
            $table->index(['status', 'purchased_on']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE purchases
                ADD CONSTRAINT purchases_amounts_check CHECK (total >= 0 AND paid >= 0 AND paid <= total),
                ADD CONSTRAINT purchases_status_check CHECK (status IN ('unpaid', 'partially_paid', 'paid', 'cancelled')),
                ADD CONSTRAINT purchases_cancellation_check CHECK (
                    (status = 'cancelled') = (cancelled_at IS NOT NULL)
                    AND (status <> 'cancelled' OR (cancelled_by IS NOT NULL AND cancelled_reason IS NOT NULL))
                )
            SQL);

        $changed = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_COLUMNS,
        ));

        DB::unprepared(<<<SQL
            CREATE TRIGGER purchases_guard_update BEFORE UPDATE ON purchases
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'cancelled' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a cancelled purchase cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a recorded purchase cannot be rewritten';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER purchases_no_delete BEFORE DELETE ON purchases
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a purchase is cancelled, never deleted'
            SQL);

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 10, 3);
            $table->decimal('total', 12, 2);
            $table->decimal('unit_price', 12, 4);
            $table->timestamps();

            $table->unique(['purchase_id', 'material_id']);
            $table->index(['material_id', 'purchase_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE purchase_items
                ADD CONSTRAINT purchase_items_amounts_check CHECK (
                    quantity > 0 AND total >= 0
                    -- Within the last decimal: MariaDB divides at its own precision, PHP at BCMath's.
                    AND ABS(unit_price - total / quantity) <= 0.0001
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER purchase_items_no_update BEFORE UPDATE ON purchase_items
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchase_items: a line of a recorded purchase cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER purchase_items_no_delete BEFORE DELETE ON purchase_items
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchase_items: a line of a recorded purchase cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS purchase_items_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS purchase_items_no_delete');
        Schema::dropIfExists('purchase_items');

        DB::unprepared('DROP TRIGGER IF EXISTS purchases_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS purchases_no_delete');
        Schema::dropIfExists('purchases');
    }
};
