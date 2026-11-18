<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payment recorded on its own (an institution's payment ahead, from the
 * order's screen) carries the request token of the page that sent it, so
 * a double tap records it once. Payments made with a sale have none: the
 * sale's own token covers them. Unique, and fixed like the rest.
 */
return new class extends Migration
{
    /** What can never change once a payment is recorded. */
    private const array FIXED_COLUMNS = [
        'kind', 'method', 'amount', 'customer_id', 'order_id', 'shift_id', 'transfer_method_id',
        'reference', 'received_at', 'received_by', 'created_at',
    ];

    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('request_token')->nullable()->unique()->after('reference');
        });

        $this->guard([...self::FIXED_COLUMNS, 'request_token']);
    }

    public function down(): void
    {
        $this->guard(self::FIXED_COLUMNS);

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['request_token']);
            $table->dropColumn('request_token');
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
