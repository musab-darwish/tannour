<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much of an initiative's subsidized bread one person may buy in a day
 * (null: no limit, and nobody is asked for an ID), and who bought some.
 * An ID number is never stored, only its keyed hash, for a week.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('initiatives', function (Blueprint $table) {
            $table->decimal('per_person_limit_kg', 10, 3)->nullable()->after('subsidized_price');
        });

        DB::statement('ALTER TABLE initiatives ADD CONSTRAINT initiatives_limit_check CHECK (per_person_limit_kg IS NULL OR (per_person_limit_kg > 0 AND subsidized_price IS NOT NULL))');

        Schema::create('subsidized_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->unique()->constrained()->restrictOnDelete();
            $table->char('id_hash', 64)->index();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subsidized_claims');
        DB::statement('ALTER TABLE initiatives DROP CHECK initiatives_limit_check');

        Schema::table('initiatives', function (Blueprint $table) {
            $table->dropColumn('per_person_limit_kg');
        });
    }
};
