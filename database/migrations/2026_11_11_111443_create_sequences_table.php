<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Numbering counters (invoices now; flour receipts later). Each row holds
 * the next number to hand out. It is read and moved on only by
 * App\Services\SequenceService, under a row lock, so two cashiers saving
 * at the same moment can never get the same number.
 *
 * A row is created the first time its sequence is used, starting at 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
