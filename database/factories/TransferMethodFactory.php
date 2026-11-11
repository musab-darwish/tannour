<?php

namespace Database\Factories;

use App\Models\TransferMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransferMethod>
 */
class TransferMethodFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->numerify('تطبيق ###'),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
