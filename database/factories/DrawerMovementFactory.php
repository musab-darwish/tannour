<?php

namespace Database\Factories;

use App\Enums\DrawerDirection;
use App\Models\DrawerMovement;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DrawerMovement>
 */
class DrawerMovementFactory extends Factory
{
    /**
     * Define the model's default state: 100 taken out for the owner.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shift_id' => Shift::factory(),
            'direction' => DrawerDirection::Out,
            'amount' => '100.00',
            'note' => 'تسليم لصاحب المخبز',
            'recorded_by' => User::factory(),
        ];
    }
}
