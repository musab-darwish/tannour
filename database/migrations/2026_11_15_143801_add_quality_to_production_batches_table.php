<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The quality of what was baked: the monitor rates each batch good,
 * acceptable or bad as they confirm it, with a note that says why when
 * it is bad.
 *
 * Only a confirmed batch has a rating. Batches confirmed before this part
 * keep none (the update trigger freezes a decided batch, and inventing a
 * rating would be false); the service requires one from now on.
 * The trigger needs no change: it freezes the recorded columns and every
 * decided batch, so the rating is set once, with the decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_batches', function (Blueprint $table) {
            $table->string('quality', 20)->nullable()->after('decision_note');
            $table->string('quality_note', 500)->nullable()->after('quality');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE production_batches
                ADD CONSTRAINT production_batches_quality_check CHECK (
                    (quality IS NULL OR quality IN ('good', 'acceptable', 'bad'))
                    AND (quality IS NULL OR status = 'verified')
                    AND (quality_note IS NULL OR quality IS NOT NULL)
                    AND (quality IS NULL OR quality <> 'bad' OR quality_note IS NOT NULL)
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE production_batches DROP CONSTRAINT production_batches_quality_check');

        Schema::table('production_batches', function (Blueprint $table) {
            $table->dropColumn(['quality', 'quality_note']);
        });
    }
};
