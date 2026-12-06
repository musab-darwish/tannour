<?php

namespace Database\Factories;

use App\Enums\PayFrequency;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Worker>
 */
class WorkerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'عامل '.fake()->unique()->numberBetween(1, 99999),
            'phone' => null,
            'job' => 'خبّاز',
            'started_on' => today()->subMonth(),
            'pay_frequency' => PayFrequency::Weekly,
            'is_active' => true,
        ];
    }
}
