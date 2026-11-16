<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * An open order row on its own, for tests that only need one to exist.
 * Real orders go through OrderService.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory()->institution(),
            'product_id' => Product::factory(),
            'deliver_at' => now()->addDay()->setTime(7, 0),
            'weight_kg' => '50.000',
            'unit_price' => '5.00',
            'status' => OrderStatus::New,
            'created_by' => User::factory(),
            'request_token' => (string) Str::uuid(),
        ];
    }
}
