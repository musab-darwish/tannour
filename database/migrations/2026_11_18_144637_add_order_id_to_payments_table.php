<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An institution's payment can name the order it was paid for (a payment
 * in advance, before delivery: 6.6). It belongs to a customer, then, and
 * like everything else on a payment it never changes once recorded.
 */
return new class extends Migration
{
    /** What can never change once a payment is recorded. */
    private const array FIXED_COLUMNS = [
        'kind', 'method', 'amount', 'customer_id', 'shift_id', 'transfer_method_id',
        'reference', 'received_at', 'received_by', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->after('customer_id')->constrained()->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_order_check CHECK (order_id IS NULL OR customer_id IS NOT NULL)');

        $this->guard([...self::FIXED_COLUMNS, 'order_id']);
    }

    public function down(): void
    {
        $this->guard(self::FIXED_COLUMNS);

        DB::statement('ALTER TABLE payments DROP CHECK payments_order_check');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
        });
    }

    /**
     * Rebuild the update trigger: only a pending payment is decided on
     * (confirmed or rejected), and the fixed columns never change.
     *
     * @param  list<string>  $fixed
     */
    private function guard(array $fixed): void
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
};
