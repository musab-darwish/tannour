<?php

use App\Enums\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Giving an institution its credit back (one that stopped ordering).
 *
 * - The refund is a payment of kind "refund", with its reason in `note`.
 * - credit_refunds says which payments the refunded money came from, so
 *   that money is never spread over an invoice again: a payment's money is
 *   its allocations still holding money, plus what was refunded from it,
 *   and never more than its amount (checked on both tables).
 * - "Refund an institution's credit" is a sensitive permission, granted to
 *   nobody by default (the bakery owner passes every check anyway).
 *
 * Append-only, like every payment record.
 */
return new class extends Migration
{
    /** What can never change once a payment is recorded. */
    private const array FIXED_COLUMNS = [
        'kind', 'method', 'amount', 'customer_id', 'order_id', 'shift_id', 'transfer_method_id',
        'reference', 'request_token', 'received_at', 'received_by', 'created_at',
    ];

    /** A payment's allocations that still hold their money (see PaymentService::holdingMoney()). */
    private const string HOLDING = <<<'SQL'
        SELECT COALESCE(SUM(held.amount), 0)
        FROM payment_allocations held
        JOIN invoices ON invoices.id = held.invoice_id
        WHERE held.payment_id = NEW.payment_id
          AND (invoices.status <> 'cancelled' OR EXISTS (
              SELECT 1 FROM payment_allocations given_back
              JOIN payments refunds ON refunds.id = given_back.payment_id
              WHERE given_back.invoice_id = invoices.id AND refunds.kind = 'refund'
          ))
        SQL;

    public function up(): void
    {
        PermissionModel::findOrCreate(Permission::RefundCredit->value);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('payments', function (Blueprint $table) {
            $table->string('note', 500)->nullable()->after('reference');
        });

        $this->guardPayments([...self::FIXED_COLUMNS, 'note']);

        Schema::create('credit_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['refund_id', 'payment_id']);
            $table->index('payment_id');
        });

        DB::statement('ALTER TABLE credit_refunds ADD CONSTRAINT credit_refunds_amount_check CHECK (amount > 0)');

        $holding = self::HOLDING;

        DB::unprepared(<<<SQL
            CREATE TRIGGER credit_refunds_within_payment BEFORE INSERT ON credit_refunds
            FOR EACH ROW
            BEGIN
                IF (SELECT kind FROM payments WHERE id = NEW.refund_id) <> 'refund'
                    OR (SELECT kind FROM payments WHERE id = NEW.payment_id) <> 'payment'
                    OR NOT ((SELECT customer_id FROM payments WHERE id = NEW.refund_id) <=> (SELECT customer_id FROM payments WHERE id = NEW.payment_id)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_refunds: a refund of the same customer, from a payment';
                END IF;

                IF ({$holding})
                    + (SELECT COALESCE(SUM(amount), 0) FROM credit_refunds WHERE payment_id = NEW.payment_id)
                    + NEW.amount > (SELECT amount FROM payments WHERE id = NEW.payment_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_refunds: more than the payment holds';
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER credit_refunds_no_update BEFORE UPDATE ON credit_refunds
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_refunds: a refund cannot change'
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER credit_refunds_no_delete BEFORE DELETE ON credit_refunds
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_refunds: a refund cannot be deleted'
            SQL);

        // Spreading a payment over invoices now also counts what was refunded from it.
        $this->guardAllocations("({$holding}) + (SELECT COALESCE(SUM(amount), 0) FROM credit_refunds WHERE payment_id = NEW.payment_id)");
    }

    public function down(): void
    {
        $this->guardAllocations('('.self::HOLDING.')');

        DB::unprepared('DROP TRIGGER IF EXISTS credit_refunds_within_payment');
        DB::unprepared('DROP TRIGGER IF EXISTS credit_refunds_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS credit_refunds_no_delete');
        Schema::dropIfExists('credit_refunds');

        $this->guardPayments(self::FIXED_COLUMNS);

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('note');
        });

        PermissionModel::query()->where('name', Permission::RefundCredit->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  list<string>  $fixed
     */
    private function guardPayments(array $fixed): void
    {
        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", $fixed));

        DB::unprepared('DROP TRIGGER IF EXISTS payments_guard_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER payments_guard_update BEFORE UPDATE ON payments
            FOR EACH ROW
            BEGIN
                IF OLD.status <> 'pending' OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payments: only confirming or rejecting a pending payment is allowed';
                END IF;
            END
            SQL);
    }

    private function guardAllocations(string $spread): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS payment_allocations_within_payment');
        DB::unprepared(<<<SQL
            CREATE TRIGGER payment_allocations_within_payment BEFORE INSERT ON payment_allocations
            FOR EACH ROW
            BEGIN
                IF {$spread} + NEW.amount > (SELECT amount FROM payments WHERE id = NEW.payment_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment_allocations: more than the payment amount';
                END IF;
            END
            SQL);
    }
};
