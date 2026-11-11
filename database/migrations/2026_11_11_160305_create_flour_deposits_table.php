<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customers' flour: received, inspected, paid for, then drawn down as bread.
 *
 * The receipt number comes from its own sequence when the flour is received,
 * so every deposit, even a rejected one, keeps one. From payment on, the
 * deposit says what the customer bought: the weight, the fee, the ratio of
 * the day and the bread they are owed. The database guards it like an
 * invoice:
 *  - CHECK constraints keep each status consistent with its figures (an
 *    active deposit has its invoice, fee and bread; a closed one has none
 *    left; a rejected one has its reason...);
 *  - triggers refuse deletes, any change once rejected, closed or cancelled,
 *    rewriting what was paid for, and a bread balance that grows back.
 */
return new class extends Migration
{
    /** What a paid deposit can never change. */
    private const array FIXED_ONCE_PAID = [
        'receipt_number', 'customer_id', 'pricing_mode', 'bags_count', 'flour_kg',
        'fee_total', 'bread_ratio', 'bread_kg_entitled', 'invoice_id', 'received_at', 'received_by',
    ];

    public function up(): void
    {
        Schema::create('flour_deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('receipt_number')->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('pricing_mode', 10);
            $table->unsignedInteger('bags_count')->nullable();
            $table->decimal('flour_kg', 10, 3);
            $table->dateTime('received_at');
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();

            $table->dateTime('inspected_at')->nullable();
            $table->foreignId('inspected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 300)->nullable();

            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->decimal('fee_total', 12, 2)->nullable();
            $table->decimal('bread_ratio', 6, 3)->nullable();
            $table->decimal('bread_kg_entitled', 10, 3)->nullable();
            $table->decimal('bread_kg_remaining', 10, 3)->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('closed_at')->nullable();

            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index(['status', 'received_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE flour_deposits
                ADD CONSTRAINT flour_deposits_amounts_check CHECK (
                    flour_kg > 0
                    -- A CHECK fails only when FALSE, and "NULL > 0" is NULL, not FALSE: say IS NOT NULL.
                    AND (pricing_mode = 'kg' OR (pricing_mode = 'bag' AND bags_count IS NOT NULL AND bags_count > 0))
                    AND (bread_kg_remaining IS NULL OR (bread_kg_remaining >= 0 AND bread_kg_remaining <= bread_kg_entitled))
                ),
                ADD CONSTRAINT flour_deposits_status_check CHECK (
                    (status = 'pending' AND invoice_id IS NULL AND inspected_at IS NULL)
                    OR (status = 'rejected' AND rejection_reason IS NOT NULL AND inspected_at IS NOT NULL AND invoice_id IS NULL)
                    OR (status = 'accepted' AND inspected_at IS NOT NULL AND invoice_id IS NULL)
                    OR (status IN ('active', 'closed') AND invoice_id IS NOT NULL AND fee_total IS NOT NULL AND bread_ratio IS NOT NULL
                        AND bread_kg_entitled IS NOT NULL AND bread_kg_remaining IS NOT NULL AND activated_at IS NOT NULL)
                    OR (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancelled_reason IS NOT NULL)
                ),
                ADD CONSTRAINT flour_deposits_closed_check CHECK (status <> 'closed' OR (bread_kg_remaining = 0 AND closed_at IS NOT NULL))
            SQL);

        $rewritten = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_ONCE_PAID,
        ));

        DB::unprepared(<<<SQL
            CREATE TRIGGER flour_deposits_guard_update BEFORE UPDATE ON flour_deposits
            FOR EACH ROW
            BEGIN
                IF OLD.status IN ('rejected', 'closed', 'cancelled') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a finished deposit cannot change';
                END IF;
                IF OLD.invoice_id IS NOT NULL AND ({$rewritten}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a paid deposit cannot be rewritten';
                END IF;
                IF NEW.bread_kg_remaining > OLD.bread_kg_remaining THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a bread balance only goes down';
                END IF;
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER flour_deposits_no_delete BEFORE DELETE ON flour_deposits
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a deposit is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_no_delete');
        Schema::dropIfExists('flour_deposits');
    }
};
