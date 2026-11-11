<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Price history. A price is never edited: each change is a new row with the
 * moment it starts to apply. The price in force at any moment is the row
 * of that type with the latest `effective_from` not after that moment
 * (the most recently entered one if two start at the same moment).
 *
 * A product_id column joins in phase 2, when the products table exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prices', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->decimal('value', 12, 2);
            $table->dateTime('effective_from');
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            // The lookup above: one type, newest start first.
            $table->index(['type', 'effective_from', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prices');
    }
};
