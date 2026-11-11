<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People and institutions the bakery keeps a record of: individuals who
 * leave flour for baking, and institutions that order and may pay later.
 * A walk-in buyer at the counter is never recorded here.
 *
 * Archived, never deleted: invoices and deposits will point to a customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->index();
            $table->string('name', 100);
            $table->string('phone', 20)->index();
            // Institutions only.
            $table->string('contact_person', 100)->nullable();
            $table->string('address', 200)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
