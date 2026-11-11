<?php

namespace Database\Factories;

use App\Enums\CustomerType;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    /**
     * Define the model's default state: an individual.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => CustomerType::Individual,
            'name' => fake()->name(),
            'phone' => fake()->numerify('059#######'),
            'contact_person' => null,
            'address' => null,
            'notes' => null,
            'is_active' => true,
        ];
    }

    public function institution(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => CustomerType::Institution,
            'name' => 'جمعية '.fake()->lastName(),
            'contact_person' => fake()->name(),
            'address' => fake()->city(),
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
