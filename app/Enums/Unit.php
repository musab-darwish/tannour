<?php

namespace App\Enums;

/**
 * How a product is measured and priced. The bakery sells by the kilo;
 * the flour service's bag joins with invoice items.
 */
enum Unit: string
{
    case Kilogram = 'kg';

    public function label(): string
    {
        return match ($this) {
            self::Kilogram => 'كيلو',
        };
    }

    /** Short form after a number: "2.5 كغ". */
    public function symbol(): string
    {
        return match ($this) {
            self::Kilogram => 'كغ',
        };
    }

    /** After a price: "6.00 ₪ للكيلو". */
    public function perLabel(): string
    {
        return match ($this) {
            self::Kilogram => 'للكيلو',
        };
    }
}
