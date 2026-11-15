<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductCount;
use App\Models\User;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A count row on its own: an opening balance, the one shape that needs no
 * records behind it. Real counts go through ProductCountService.
 *
 * @extends Factory<ProductCount>
 */
class ProductCountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'work_day' => WorkDay::today(),
            'counted_at' => now(),
            'is_opening' => true,
            'opening_kg' => '10.000',
            'expected_kg' => '10.000',
            'actual_kg' => '10.000',
            'difference_kg' => '0.000',
            'counted_by' => User::factory(),
            'request_token' => (string) Str::uuid(),
        ];
    }
}
