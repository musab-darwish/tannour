<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many times an invoice has been printed. The first print is the
 * original; every later one says "نسخة" on the paper, so a reprinted
 * receipt can never pass for a second sale.
 *
 * Not one of the columns the invoices trigger fixes, so it may still change
 * after the invoice is issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('printed_count')->default(0)->after('request_token');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('printed_count');
        });
    }
};
