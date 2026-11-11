<?php

namespace Database\Seeders;

use App\Enums\PriceType;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Demo prices for local development, with one earlier bread price so the
 * history has something to show. A real bakery sets its own on the screen.
 */
class PriceSeeder extends Seeder
{
    public function run(): void
    {
        $owner = User::query()->firstOrFail();
        $bread = Product::query()->orderBy('id')->firstOrFail();

        $prices = [
            [PriceType::BreadPerKg, '5.50', 60, 'السعر عند الافتتاح'],
            [PriceType::BreadPerKg, '6.00', 20, 'ارتفاع سعر الطحين'],
            [PriceType::BakingFeePerKg, '2.00', 60, null],
            [PriceType::BakingFeePerBag, '40.00', 60, null],
        ];

        foreach ($prices as [$type, $value, $daysAgo, $note]) {
            Price::create([
                'type' => $type,
                'product_id' => $type->belongsToProduct() ? $bread->id : null,
                'value' => $value,
                'effective_from' => now()->subDays($daysAgo),
                'note' => $note,
                'created_by' => $owner->id,
            ]);
        }
    }
}
