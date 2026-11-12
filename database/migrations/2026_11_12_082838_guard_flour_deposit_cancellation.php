<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a paid deposit, guarded in the database too. A paid deposit
 * becomes "cancelled" only together with its invoice (the fee was given
 * back first), and only while nothing was taken from it: its balance is
 * still everything it was owed. An unpaid one has neither money nor flour
 * in the store, so it cancels freely (with its reason, as the CHECK says).
 *
 * The rest of the guard stays as the corrections left it.
 */
return new class extends Migration
{
    private const array FIXED_ONCE_PAID = [
        'receipt_number', 'customer_id', 'pricing_mode', 'bags_count', 'flour_kg',
        'fee_total', 'bread_ratio', 'bread_kg_entitled', 'invoice_id', 'received_at', 'received_by',
    ];

    public function up(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_guard_update');
        DB::unprepared($this->depositGuard(cancellation: true));
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_guard_update');
        DB::unprepared($this->depositGuard(cancellation: false));
    }

    private function depositGuard(bool $cancellation): string
    {
        $rewritten = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_ONCE_PAID,
        ));

        $cancelled = $cancellation
            ? <<<'SQL'
                IF NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND OLD.invoice_id IS NOT NULL AND (
                    NOT (NEW.bread_kg_remaining <=> NEW.bread_kg_entitled)
                    OR NOT EXISTS (SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.status = 'cancelled')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a paid deposit is cancelled only untouched, with its invoice';
                END IF;
                SQL
            : '';

        return <<<SQL
            CREATE TRIGGER flour_deposits_guard_update BEFORE UPDATE ON flour_deposits
            FOR EACH ROW
            BEGIN
                IF OLD.status IN ('rejected', 'cancelled') OR (OLD.status = 'closed' AND NEW.status <> 'active') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a finished deposit cannot change';
                END IF;
                IF OLD.invoice_id IS NOT NULL AND ({$rewritten}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a paid deposit cannot be rewritten';
                END IF;
                IF NOT (NEW.bread_kg_remaining <=> OLD.bread_kg_remaining) AND OLD.bread_kg_remaining IS NOT NULL
                    AND NEW.bread_kg_remaining <> NEW.bread_kg_entitled
                        - COALESCE((SELECT SUM(w.bread_kg) FROM flour_withdrawals w WHERE w.flour_deposit_id = NEW.id), 0)
                        + COALESCE((SELECT SUM(r.bread_kg) FROM flour_withdrawal_reversals r
                                    JOIN flour_withdrawals w ON w.id = r.flour_withdrawal_id
                                    WHERE w.flour_deposit_id = NEW.id), 0) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: the bread balance must match its withdrawals';
                END IF;
                {$cancelled}
            END
            SQL;
    }
};
