<?php

namespace App\Enums;

/**
 * The prices the bakery sets in advance.
 *
 * Two prices from the spec are not here because they are not set in
 * advance: an institution's price is agreed per order (suggested from
 * BreadPerKg), and a subsidized price belongs to its initiative.
 */
enum PriceType: string
{
    case BreadPerKg = 'bread_per_kg';
    case BakingFeePerKg = 'baking_fee_per_kg';
    case BakingFeePerBag = 'baking_fee_per_bag';

    public function label(): string
    {
        return match ($this) {
            self::BreadPerKg => 'سعر كيلو الخبز',
            self::BakingFeePerKg => 'أجرة خبز الكيلو',
            self::BakingFeePerBag => 'أجرة الكيس',
        };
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
