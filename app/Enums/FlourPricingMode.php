<?php

namespace App\Enums;

/**
 * How the baking fee of a flour deposit is worked out: per kilo of flour,
 * or per full bag (the cashier chooses).
 */
enum FlourPricingMode: string
{
    case PerKilogram = 'kg';
    case PerBag = 'bag';

    public function label(): string
    {
        return match ($this) {
            self::PerKilogram => 'بالكيلو',
            self::PerBag => 'بالكيس',
        };
    }

    /** The price that applies. */
    public function priceType(): PriceType
    {
        return match ($this) {
            self::PerKilogram => PriceType::BakingFeePerKg,
            self::PerBag => PriceType::BakingFeePerBag,
        };
    }
}
