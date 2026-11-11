<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invoices for tests. Real invoices are issued only by the sale services,
 * which take their number from SequenceService; here numbers are just
 * unique.
 *
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * Define the model's default state: a paid direct sale of 2 kg at 6.00.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fake()->unique()->numberBetween(1, 9_999_999),
            'type' => InvoiceType::Direct,
            'status' => InvoiceStatus::Paid,
            'issued_at' => now(),
            'issued_by' => User::factory(),
            'subtotal' => '12.00',
            'discount' => '0.00',
            'rounding' => '0.00',
            'total' => '12.00',
            'paid' => '12.00',
            'issuer' => ['bakery_name' => 'مخبز تجريبي', 'bakery_address' => null, 'bakery_phone' => null],
        ];
    }

    /**
     * An institution invoice, not paid yet.
     */
    public function forInstitution(?Customer $customer = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => InvoiceType::Institution,
            'status' => InvoiceStatus::Unpaid,
            'customer_id' => $customer?->id ?? Customer::factory()->institution(),
            'paid' => '0.00',
            'due_date' => today()->addDays(30),
        ]);
    }

    /**
     * Adds the line that matches the default amounts (2 kg × 6.00).
     */
    public function withItem(): static
    {
        return $this->has(InvoiceItem::factory(), 'items');
    }
}
