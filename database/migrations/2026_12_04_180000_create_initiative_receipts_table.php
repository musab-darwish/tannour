<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What really arrived from a sponsor: a quantity of a material (into stock),
 * or an amount of money (kept out of the drawers and out of stock). Never
 * deleted or rewritten; a mistake is cancelled once, with its reason.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'initiative_id', 'material_id', 'quantity', 'amount', 'notes', 'received_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('initiative_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('initiative_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('quantity', 10, 3)->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('notes', 200)->nullable();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE initiative_receipts ADD CONSTRAINT initiative_receipts_check CHECK (
                (material_id IS NULL) = (quantity IS NULL)
                AND (material_id IS NULL) = (amount IS NOT NULL)
                AND (quantity IS NULL OR quantity > 0)
                AND (amount IS NULL OR amount > 0)
                AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
            )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER initiative_receipts_guard_update BEFORE UPDATE ON initiative_receipts
            FOR EACH ROW
            BEGIN
                IF OLD.cancelled_at IS NOT NULL OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'initiative_receipts: only cancelling it, once, is allowed';
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER initiative_receipts_no_delete BEFORE DELETE ON initiative_receipts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'initiative_receipts: a receipt is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS initiative_receipts_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS initiative_receipts_no_delete');
        Schema::dropIfExists('initiative_receipts');
    }
};
