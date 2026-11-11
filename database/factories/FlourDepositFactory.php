<?php

namespace Database\Factories;

use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Deposits for tests. Real ones go through the flour service, which takes
 * the receipt number from its sequence; here numbers are just unique.
 *
 * @extends Factory<FlourDeposit>
 */
class FlourDepositFactory extends Factory
{
    /**
     * Define the model's default state: 25 kg received, waiting for inspection.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'receipt_number' => fake()->unique()->numberBetween(1, 9_999_999),
            'customer_id' => Customer::factory(),
            'status' => FlourDepositStatus::Pending,
            'pricing_mode' => FlourPricingMode::PerKilogram,
            'flour_kg' => '25.000',
            'received_at' => now(),
            'received_by' => User::factory(),
        ];
    }

    public function accepted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => FlourDepositStatus::Accepted,
            'inspected_at' => now(),
            'inspected_by' => User::factory(),
        ]);
    }

    /**
     * Paid for: 25 kg of flour at 2.00 a kilo, owed 25 kg of bread.
     */
    public function active(): static
    {
        return $this->accepted()->state(fn (array $attributes) => [
            'status' => FlourDepositStatus::Active,
            'invoice_id' => Invoice::factory()->state([
                'type' => InvoiceType::FlourService,
                'subtotal' => '50.00',
                'total' => '50.00',
                'paid' => '50.00',
            ]),
            'fee_total' => '50.00',
            'bread_ratio' => '1.000',
            'bread_kg_entitled' => '25.000',
            'bread_kg_remaining' => '25.000',
            'activated_at' => now(),
        ]);
    }
}
