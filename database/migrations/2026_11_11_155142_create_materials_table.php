<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the bakery keeps in stock: flour, yeast, salt, fuel, bags...
 *
 * A material's balance is never stored: it is the sum of its stock
 * movements. `code` names the materials the system itself relies on
 * (flour, for the flour service) so they are found even if renamed; the
 * others have none. Flour is created here: every bakery has it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->nullable()->unique();
            $table->string('name', 100)->unique();
            $table->string('unit', 10);
            $table->decimal('min_stock', 10, 3)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('materials')->insert([
            'code' => 'flour',
            'name' => 'طحين',
            'unit' => 'kg',
            'min_stock' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('materials');
    }
};
