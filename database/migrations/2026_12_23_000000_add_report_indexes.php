<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports read invoices and payments by a range of moments. The indexes
 * already there begin with the status, and "not cancelled" is a range on
 * it, so the moment after it goes unused: a month's report read a whole
 * year of invoices. An index on the moment alone serves every period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->index('issued_at');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex(['issued_at']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['received_at']);
        });
    }
};
