<?php

namespace Database\Seeders;

use App\Models\TransferMethod;
use Illuminate\Database\Seeder;

/**
 * The usual transfer methods, as a starting list for a new bakery.
 *
 * Runs only on an empty table, so running it again never brings back a
 * method the bakery renamed.
 */
class TransferMethodSeeder extends Seeder
{
    public function run(): void
    {
        if (TransferMethod::query()->exists()) {
            return;
        }

        foreach (['بنك فلسطين', 'PalPay', 'جوال باي'] as $name) {
            TransferMethod::create(['name' => $name]);
        }
    }
}
