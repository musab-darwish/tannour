<?php

namespace Database\Factories;

use App\Enums\ProductionBatchStatus;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A batch row on its own, without materials or stock: for tests that only
 * need one to exist. Real batches go through ProductionService.
 *
 * @extends Factory<ProductionBatch>
 */
class ProductionBatchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'flour_kg' => '50.000',
            'bread_kg' => '48.000',
            'waste_kg' => '1.000',
            'bread_ratio' => '1.000',
            'produced_at' => now(),
            'recorded_by' => User::factory(),
            'status' => ProductionBatchStatus::Pending,
        ];
    }
}
