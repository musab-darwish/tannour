<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the bakery sells. One product for now, baladi bread, created here
 * rather than in a seeder: every bakery has it, on every server, and the
 * next migration links the existing bread prices to it.
 *
 * A product is archived, never deleted: invoices will point to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('unit', 10);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('products')->insert([
            'name' => 'خبز بلدي',
            'unit' => 'kg',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
