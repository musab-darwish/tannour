<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correcting a wrong withdrawal (10 typed instead of 1): bread given back
 * to the balance, linked to the withdrawal it corrects, with the reason
 * and who did it. The withdrawal itself is never changed; at most one
 * correction per withdrawal, never more than it took.
 *
 * The deposit's guard changes with it. Its bread balance no longer "only
 * goes down": it must always equal what was owed − every withdrawal +
 * every correction, so it can only move together with a recorded
 * withdrawal or correction. A closed deposit may reopen that way (its last
 * withdrawal was the mistake); a rejected or cancelled one never changes.
 */
return new class extends Migration
{
    private const array FIXED_ONCE_PAID = [
        'receipt_number', 'customer_id', 'pricing_mode', 'bags_count', 'flour_kg',
        'fee_total', 'bread_ratio', 'bread_kg_entitled', 'invoice_id', 'received_at', 'received_by',
    ];

    public function up(): void
    {
        Schema::create('flour_withdrawal_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flour_withdrawal_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('bread_kg', 10, 3);
            $table->string('reason', 300);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE flour_withdrawal_reversals ADD CONSTRAINT flour_withdrawal_reversals_check CHECK (bread_kg > 0)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER flour_withdrawal_reversals_no_update BEFORE UPDATE ON flour_withdrawal_reversals
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_withdrawal_reversals: a correction cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER flour_withdrawal_reversals_no_delete BEFORE DELETE ON flour_withdrawal_reversals
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_withdrawal_reversals: a correction cannot be deleted'
            SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_guard_update');
        DB::unprepared($this->depositGuard(ledger: true));
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flour_deposits_guard_update');
        DB::unprepared($this->depositGuard(ledger: false));

        DB::unprepared('DROP TRIGGER IF EXISTS flour_withdrawal_reversals_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS flour_withdrawal_reversals_no_delete');
        Schema::dropIfExists('flour_withdrawal_reversals');
    }

    /**
     * The deposit's update guard: the ledger version (this migration), or
     * the "only goes down" version it replaces (to roll back).
     */
    private function depositGuard(bool $ledger): string
    {
        $rewritten = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_ONCE_PAID,
        ));

        $finished = $ledger
            ? <<<'SQL'
                IF OLD.status IN ('rejected', 'cancelled') OR (OLD.status = 'closed' AND NEW.status <> 'active') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a finished deposit cannot change';
                END IF;
                SQL
            : <<<'SQL'
                IF OLD.status IN ('rejected', 'closed', 'cancelled') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a finished deposit cannot change';
                END IF;
                SQL;

        $balance = $ledger
            ? <<<'SQL'
                IF NOT (NEW.bread_kg_remaining <=> OLD.bread_kg_remaining) AND OLD.bread_kg_remaining IS NOT NULL
                    AND NEW.bread_kg_remaining <> NEW.bread_kg_entitled
                        - COALESCE((SELECT SUM(w.bread_kg) FROM flour_withdrawals w WHERE w.flour_deposit_id = NEW.id), 0)
                        + COALESCE((SELECT SUM(r.bread_kg) FROM flour_withdrawal_reversals r
                                    JOIN flour_withdrawals w ON w.id = r.flour_withdrawal_id
                                    WHERE w.flour_deposit_id = NEW.id), 0) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: the bread balance must match its withdrawals';
                END IF;
                SQL
            : <<<'SQL'
                IF NEW.bread_kg_remaining > OLD.bread_kg_remaining THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a bread balance only goes down';
                END IF;
                SQL;

        return <<<SQL
            CREATE TRIGGER flour_deposits_guard_update BEFORE UPDATE ON flour_deposits
            FOR EACH ROW
            BEGIN
                {$finished}
                IF OLD.invoice_id IS NOT NULL AND ({$rewritten}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'flour_deposits: a paid deposit cannot be rewritten';
                END IF;
                {$balance}
            END
            SQL;
    }
};
