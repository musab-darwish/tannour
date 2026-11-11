<?php

namespace Database\Factories;

use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    /**
     * Define the model's default state: a shift opened this morning, still open.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'opened_at' => today()->setTime(6, 0),
            'opening_cash' => '200.00',
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'closed_at' => now(),
            'counted_cash' => $attributes['opening_cash'],
            'expected_cash' => $attributes['opening_cash'],
            'difference' => '0.00',
        ]);
    }

    public function openedAt(\DateTimeInterface $moment): static
    {
        return $this->state(fn (array $attributes) => [
            'opened_at' => $moment,
        ]);
    }
}
