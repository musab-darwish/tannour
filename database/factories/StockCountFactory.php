<?php

namespace Database\Factories;

use App\Enums\StockCountStatus;
use App\Models\StockCount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A count row on its own, without lines: for tests that only need one to
 * exist. Real counts go through StockCountService.
 *
 * @extends Factory<StockCount>
 */
class StockCountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'status' => StockCountStatus::Draft,
            'started_by' => User::factory(),
        ];
    }
}
