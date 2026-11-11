<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale price belongs to a product; the baking fees belong to the flour
 * service, so their product_id stays empty.
 *
 * Linking the existing bread prices is an UPDATE, which the append-only
 * trigger refuses. So the trigger is lifted for that one statement and put
 * back right after, even if the statement fails. Adding the column itself
 * is not an UPDATE and needs no such step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('type')->constrained()->restrictOnDelete();

            // The lookup: one type of one product, newest start first.
            $table->index(['type', 'product_id', 'effective_from', 'id']);
            $table->dropIndex(['type', 'effective_from', 'id']);
        });

        $productId = DB::table('products')->orderBy('id')->value('id');

        DB::unprepared('DROP TRIGGER IF EXISTS prices_no_update');

        try {
            DB::table('prices')
                ->where('type', 'bread_per_kg')
                ->whereNull('product_id')
                ->update(['product_id' => $productId]);
        } finally {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER prices_no_update BEFORE UPDATE ON prices
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prices are append-only: rows cannot be updated'
                SQL);
        }
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->index(['type', 'effective_from', 'id']);
            $table->dropIndex(['type', 'product_id', 'effective_from', 'id']);
            $table->dropConstrainedForeignId('product_id');
        });
    }
};
