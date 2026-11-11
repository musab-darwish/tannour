<?php

namespace Database\Factories;

use App\Enums\Unit;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Extra products for tests. The bakery's own product, baladi bread, is
 * created by its migration and is always there.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'منتج '.fake()->unique()->numberBetween(1, 99999),
            'unit' => Unit::Kilogram,
            'is_active' => true,
        ];
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
