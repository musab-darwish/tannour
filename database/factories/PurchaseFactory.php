<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A purchase row on its own, without lines or stock: for tests that only
 * need one to exist. Real purchases go through PurchaseService.
 *
 * @extends Factory<Purchase>
 */
class PurchaseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fake()->unique()->numberBetween(1, 999999),
            'supplier_id' => Supplier::factory(),
            'supplier_reference' => null,
            'purchased_on' => today(),
            'total' => '100.00',
            'paid' => '0.00',
            'status' => InvoiceStatus::Unpaid,
            'recorded_by' => User::factory(),
        ];
    }
}
