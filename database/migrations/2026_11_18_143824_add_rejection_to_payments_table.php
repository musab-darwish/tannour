<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A transfer that never arrived (a wrong number, a transfer that does not
 * exist) is rejected, with who rejected it, when and why. It stays, and its
 * reference stays taken, but it no longer holds anything of its invoices.
 *
 * Guarded by the database as well:
 *  - status is one of confirmed, pending, rejected, and rejected exactly
 *    when someone rejected it with a reason;
 *  - the update trigger now lets a pending payment become confirmed or
 *    rejected, and nothing else: a confirmed or rejected payment is final.
 */
return new class extends Migration
{
    /** What can never change once a payment is recorded (as in the payments migration). */
    private const array FIXED_COLUMNS = [
        'kind', 'method', 'amount', 'customer_id', 'shift_id', 'transfer_method_id',
        'reference', 'received_at', 'received_by', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dateTime('rejected_at')->nullable()->after('confirmed_by');
            $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->restrictOnDelete();
            $table->string('rejected_reason', 500)->nullable()->after('rejected_by');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payments
                ADD CONSTRAINT payments_status_check CHECK (status IN ('confirmed', 'pending', 'rejected')),
                ADD CONSTRAINT payments_rejection_check CHECK (
                    (status = 'rejected') = (rejected_at IS NOT NULL AND rejected_by IS NOT NULL AND rejected_reason IS NOT NULL)
                )
            SQL);

        $this->guard("OLD.status <> 'pending'", 'payments: only confirming or rejecting a pending payment is allowed');
    }

    public function down(): void
    {
        $this->guard("OLD.status = 'confirmed'", 'payments: only confirming a pending payment is allowed');

        DB::statement('ALTER TABLE payments DROP CHECK payments_status_check, DROP CHECK payments_rejection_check');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['rejected_at', 'rejected_reason']);
        });
    }

    /** Rebuild the update trigger: refuse when $final holds or a fixed column changed. */
    private function guard(string $final, string $message): void
    {
        $changed = implode(' OR ', array_map(
            fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})",
            self::FIXED_COLUMNS,
        ));

        DB::unprepared('DROP TRIGGER IF EXISTS payments_guard_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER payments_guard_update BEFORE UPDATE ON payments
            FOR EACH ROW
            BEGIN
                IF {$final} OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}';
                END IF;
            END
            SQL);
    }
};
