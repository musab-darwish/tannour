<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lines of an invoice, written once with it and never changed.
 *
 * Each line keeps what was sold as it was at that moment: the product's
 * name (`description`), the unit and the unit price. A later price or name
 * change never reaches an old invoice.
 *
 * The line total is quantity × unit price rounded to the agorot, half up;
 * a CHECK holds the database to the same arithmetic as the code (BCMath).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('description', 150);
            $table->decimal('quantity', 10, 3);
            $table->string('unit', 10);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('total', 12, 2);
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE invoice_items
                ADD CONSTRAINT invoice_items_amounts_check CHECK (quantity > 0 AND unit_price >= 0),
                ADD CONSTRAINT invoice_items_total_check CHECK (total = ROUND(quantity * unit_price, 2))
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoice_items_no_update BEFORE UPDATE ON invoice_items
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoice_items: a line of an issued invoice cannot change'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoice_items_no_delete BEFORE DELETE ON invoice_items
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoice_items: a line of an issued invoice cannot be deleted'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invoice_items_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS invoice_items_no_delete');
        Schema::dropIfExists('invoice_items');
    }
};
