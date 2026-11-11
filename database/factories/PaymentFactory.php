<?php

namespace Database\Factories;

use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Payments for tests that need one to exist. Real payments go through
 * PaymentService, which also allocates them and checks every rule.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state: confirmed cash, in a shift.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => PaymentKind::Payment,
            'method' => PaymentMethod::Cash,
            'amount' => '12.00',
            'shift_id' => Shift::factory(),
            'status' => PaymentStatus::Confirmed,
            'received_at' => now(),
            'received_by' => User::factory(),
            'confirmed_at' => now(),
            'confirmed_by' => fn (array $attributes) => $attributes['received_by'],
        ];
    }

    public function transfer(?TransferMethod $method = null, ?string $reference = null): static
    {
        return $this->state(fn (array $attributes) => [
            'method' => PaymentMethod::Transfer,
            'shift_id' => null,
            'transfer_method_id' => $method?->id ?? TransferMethod::factory(),
            'reference' => $reference ?? strtoupper(fake()->unique()->bothify('TX######')),
        ]);
    }
}
