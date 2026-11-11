<?php

namespace App\Enums;

use App\Models\Product;

/**
 * The prices the bakery sets in advance.
 *
 * Two prices from the spec are not here because they are not set in
 * advance: an institution's price is agreed per order (suggested from
 * BreadPerKg), and a subsidized price belongs to its initiative.
 *
 * BreadPerKg is the sale price of a product (its stored value predates
 * products and is kept: old activity log entries refer to it). The two
 * baking fees belong to the flour service, not to a product.
 */
enum PriceType: string
{
    case BreadPerKg = 'bread_per_kg';
    case BakingFeePerKg = 'baking_fee_per_kg';
    case BakingFeePerBag = 'baking_fee_per_bag';

    public function label(): string
    {
        return match ($this) {
            self::BreadPerKg => 'سعر البيع',
            self::BakingFeePerKg => 'أجرة خبز الكيلو',
            self::BakingFeePerBag => 'أجرة الكيس',
        };
    }

    /** Whether each product has its own price of this type. */
    public function belongsToProduct(): bool
    {
        return $this === self::BreadPerKg;
    }

    /** "سعر خبز بلدي" for a product's price, the type's name otherwise. */
    public function titleFor(?Product $product): string
    {
        return $product !== null ? 'سعر '.$product->name : $this->label();
    }

    /** What one price buys, for display next to the amount. */
    public function unit(): string
    {
        return match ($this) {
            self::BreadPerKg, self::BakingFeePerKg => 'للكيلو',
            self::BakingFeePerBag => 'للكيس الكامل',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::BreadPerKg => 'البيع المباشر للأفراد.',
            self::BakingFeePerKg => 'خدمة الطحين: الزبون يُحضر طحينه ويدفع أجرة الخبز بالكيلو.',
            self::BakingFeePerBag => 'خدمة الطحين: سعر خاص لكيس الطحين الكامل.',
        };
    }
}
