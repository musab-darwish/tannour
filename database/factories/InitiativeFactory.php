<?php

namespace Database\Factories;

use App\Enums\InitiativeDistribution;
use App\Models\Initiative;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Initiative>
 */
class InitiativeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sponsor_id' => Sponsor::factory(),
            'name' => 'مبادرة '.fake()->unique()->numberBetween(1, 99999),
            'starts_on' => today()->subWeek(),
            'ends_on' => null,
            'distribution' => InitiativeDistribution::Free,
            'subsidized_price' => null,
        ];
    }

    public function subsidized(string $price = '2.00'): static
    {
        return $this->state(['distribution' => InitiativeDistribution::Subsidized, 'subsidized_price' => $price]);
    }
}
