<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Staff sign in with a username chosen by the owner; there is no email in the system.
            $table->string('username', 30)->unique();
            // Contact detail only — never used to sign in.
            $table->string('phone', 20)->nullable();
            $table->string('password');
            // True while the password was set by someone else: the user must replace it before doing anything.
            $table->boolean('must_change_password')->default(false);
            // Highest discount this user may give, as a percentage of the invoice. The owner has no limit.
            $table->decimal('max_discount_percent', 5, 2)->nullable();
            // Deactivated users keep their history but can no longer sign in.
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('sessions');
    }
};
