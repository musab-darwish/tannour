<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where money sent through a method actually arrives: shown to the cashier
 * and on institution invoices, so customers know where to transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_methods', function (Blueprint $table) {
            $table->string('account_holder', 100)->nullable()->after('name');
            // A bank account, an IBAN or a wallet's phone number.
            $table->string('account_number', 50)->nullable()->after('account_holder');
        });
    }

    public function down(): void
    {
        Schema::table('transfer_methods', function (Blueprint $table) {
            $table->dropColumn(['account_holder', 'account_number']);
        });
    }
};
