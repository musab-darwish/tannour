<?php

namespace Database\Factories;

use App\Enums\Unit;
use App\Models\Material;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Extra materials for tests. Flour itself is created by its migration.
 *
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'مادة '.fake()->unique()->numberBetween(1, 99999),
            'unit' => Unit::Kilogram,
            'min_stock' => '0',
            'is_active' => true,
        ];
    }
}
