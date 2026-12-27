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
            // Recorded as it opened; an outage makes the two differ (Shift::wasOpenedLate()).
            'created_at' => fn (array $attributes) => $attributes['opened_at'],
        ];
    }

    public function closed(): static
    {
        // A balanced close by its own cashier, everything left in the drawer.
        // Closures, so an overridden counted_cash flows into the rest.
        return $this->state(fn (array $attributes) => [
            'closed_at' => now(),
            'counted_cash' => $attributes['opening_cash'],
            'expected_cash' => fn (array $attributes) => $attributes['counted_cash'],
            'difference' => '0.00',
            'cash_left' => fn (array $attributes) => $attributes['counted_cash'],
            'closed_by' => fn (array $attributes) => $attributes['user_id'],
            // Recorded as it closed (Shift::wasClosedLate()).
            'updated_at' => fn (array $attributes) => $attributes['closed_at'],
        ]);
    }

    public function openedAt(\DateTimeInterface $moment): static
    {
        return $this->state(fn (array $attributes) => [
            'opened_at' => $moment,
        ]);
    }
}
