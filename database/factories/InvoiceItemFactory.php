<?php

namespace Database\Factories;

use App\Enums\InvoiceItemKind;
use App\Enums\Unit;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoiceItem>
 */
class InvoiceItemFactory extends Factory
{
    /**
     * Define the model's default state: 2 kg of the bakery's bread at 6.00.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'product_id' => fn (): ?int => Product::query()->orderBy('id')->value('id'),
            'kind' => InvoiceItemKind::Product,
            'description' => 'خبز بلدي',
            'quantity' => '2.000',
            'unit' => Unit::Kilogram,
            'unit_price' => '6.00',
            'total' => '12.00',
        ];
    }
}
