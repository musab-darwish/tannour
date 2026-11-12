<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money a supplier gave back when a paid purchase was cancelled: all of it,
 * once per purchase, into a shift's drawer (its expected cash goes up),
 * outside the drawer, or by transfer. Never changed or deleted.
 *
 * The purchases guard grows with it: a purchase that was paid becomes
 * "cancelled" only once its refund, for exactly what was paid, is recorded
 * (the refund is written first, in the same operation).
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'number', 'supplier_id', 'supplier_reference', 'purchased_on', 'total', 'recorded_by', 'request_token', 'created_at', 'is_daily',
    ];

    public function up(): void
    {
        Schema::create('supplier_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 60)->nullable();
            $table->dateTime('received_at');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['supplier_id', 'received_at']);
            $table->index(['shift_id', 'method']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE supplier_refunds
                ADD CONSTRAINT supplier_refunds_check CHECK (
                    amount > 0
                    AND method IN ('drawer_cash', 'other_cash', 'transfer')
                    AND (method = 'drawer_cash') = (shift_id IS NOT NULL)
                    AND (method <> 'transfer' OR reference IS NOT NULL)
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_refunds_no_update BEFORE UPDATE ON supplier_refunds
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_refunds: a refund cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER supplier_refunds_no_delete BEFORE DELETE ON supplier_refunds
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_refunds: a refund cannot be deleted'
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS purchases_guard_update');
        DB::unprepared($this->guard(refunds: true));
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS purchases_guard_update');
        DB::unprepared($this->guard(refunds: false));

        DB::unprepared('DROP TRIGGER IF EXISTS supplier_refunds_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS supplier_refunds_no_delete');
        Schema::dropIfExists('supplier_refunds');
    }

    private function guard(bool $refunds): string
    {
        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        $refunded = $refunds
            ? <<<'SQL'
                IF NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND NEW.paid > 0
                    AND NOT EXISTS (SELECT 1 FROM supplier_refunds r WHERE r.purchase_id = NEW.id AND r.amount = NEW.paid) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a paid purchase is cancelled only once its refund is recorded';
                END IF;
                SQL
            : '';

        return <<<SQL
            CREATE TRIGGER purchases_guard_update BEFORE UPDATE ON purchases
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'cancelled' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a cancelled purchase cannot change';
                END IF;
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchases: a recorded purchase cannot be rewritten';
                END IF;
                {$refunded}
            END
            SQL;
    }
};
