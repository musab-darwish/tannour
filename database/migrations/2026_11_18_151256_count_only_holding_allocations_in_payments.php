<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A payment is never spread beyond its amount, counting only the
 * allocations that still hold their money: on an invoice that stands, or
 * on a cancelled one whose money was given back by a refund. A cancelled
 * institution invoice whose money was not given back returned it to the
 * institution as credit (CancellationService), so that money can be spread
 * again. Same rule as PaymentService::holdingMoney().
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->guard(<<<'SQL'
            SELECT COALESCE(SUM(held.amount), 0)
            FROM payment_allocations held
            JOIN invoices ON invoices.id = held.invoice_id
            WHERE held.payment_id = NEW.payment_id
              AND (invoices.status <> 'cancelled' OR EXISTS (
                  SELECT 1 FROM payment_allocations given_back
                  JOIN payments refunds ON refunds.id = given_back.payment_id
                  WHERE given_back.invoice_id = invoices.id AND refunds.kind = 'refund'
              ))
            SQL);
    }

    public function down(): void
    {
        $this->guard('SELECT COALESCE(SUM(amount), 0) FROM payment_allocations WHERE payment_id = NEW.payment_id');
    }

    private function guard(string $spread): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS payment_allocations_within_payment');
        DB::unprepared(<<<SQL
            CREATE TRIGGER payment_allocations_within_payment BEFORE INSERT ON payment_allocations
            FOR EACH ROW
            BEGIN
                IF ({$spread}) + NEW.amount > (SELECT amount FROM payments WHERE id = NEW.payment_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment_allocations: more than the payment amount';
                END IF;
            END
            SQL);
    }
};
