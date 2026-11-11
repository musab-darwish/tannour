<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The apps and banks a transfer can arrive through. Payments will point to
 * a row here, so a method is deactivated, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfer_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_methods');
    }
};
