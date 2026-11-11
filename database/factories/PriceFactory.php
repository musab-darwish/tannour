<?php

namespace Database\Factories;

use App\Enums\PriceType;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Price>
 */
class PriceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => PriceType::BreadPerKg,
            // A sale price belongs to a product: the bakery's own, unless told otherwise.
            'product_id' => fn (array $attributes): ?int => PriceType::from(
                $attributes['type'] instanceof PriceType ? $attributes['type']->value : $attributes['type']
            )->belongsToProduct() ? Product::query()->orderBy('id')->value('id') : null,
            'value' => fake()->randomElement(['5.00', '5.50', '6.00', '6.50']),
            'effective_from' => now()->subDays(30),
            'note' => null,
            'created_by' => User::factory(),
        ];
    }

    public function ofType(PriceType $type, string $value): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => $type,
            'value' => $value,
        ]);
    }

    public function forProduct(Product $product): static
    {
        return $this->state(fn (array $attributes) => [
            'product_id' => $product->id,
        ]);
    }

    public function startingAt(\DateTimeInterface $moment): static
    {
        return $this->state(fn (array $attributes) => [
            'effective_from' => $moment,
        ]);
    }
}
