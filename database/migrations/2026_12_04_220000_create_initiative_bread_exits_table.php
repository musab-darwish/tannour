<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An initiative's bread that left without being sold: given out for free
 * (to whom, where, who received it), or spoiled (why). Never deleted or
 * rewritten; a mistake is cancelled once, with its reason.
 */
return new class extends Migration
{
    private const array FIXED_COLUMNS = [
        'initiative_id', 'bread_kg', 'organization', 'location', 'receiver', 'proof_path', 'waste_reason',
        'recorded_by', 'request_token', 'created_at',
    ];

    public function up(): void
    {
        Schema::create('initiative_bread_exits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('initiative_id')->constrained()->restrictOnDelete();
            $table->decimal('bread_kg', 10, 3);
            $table->string('organization', 120)->nullable();
            $table->string('location', 120)->nullable();
            $table->string('receiver', 120)->nullable();
            $table->string('proof_path')->nullable();
            $table->string('waste_reason', 300)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('request_token', 36)->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 500)->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE initiative_bread_exits ADD CONSTRAINT initiative_bread_exits_check CHECK (
                bread_kg > 0
                AND (organization IS NULL) = (waste_reason IS NOT NULL)
                AND (organization IS NULL) = (location IS NULL)
                AND (organization IS NULL) = (receiver IS NULL)
                AND (proof_path IS NULL OR organization IS NOT NULL)
                AND (cancelled_at IS NULL) = (cancelled_by IS NULL)
                AND (cancelled_at IS NULL) = (cancelled_reason IS NULL)
            )
            SQL);

        $changed = implode(' OR ', array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", self::FIXED_COLUMNS));

        DB::unprepared(<<<SQL
            CREATE TRIGGER initiative_bread_exits_guard_update BEFORE UPDATE ON initiative_bread_exits
            FOR EACH ROW
            BEGIN
                IF OLD.cancelled_at IS NOT NULL OR {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'initiative_bread_exits: only cancelling it, once, is allowed';
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER initiative_bread_exits_no_delete BEFORE DELETE ON initiative_bread_exits
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'initiative_bread_exits: a record is never deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS initiative_bread_exits_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS initiative_bread_exits_no_delete');
        Schema::dropIfExists('initiative_bread_exits');
    }
};
