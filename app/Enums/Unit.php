<?php

namespace App\Enums;

/**
 * How things are measured and priced. The bakery sells by the kilo; the
 * flour service may charge per full bag of flour.
 */
enum Unit: string
{
    case Kilogram = 'kg';
    case Bag = 'bag';

    public function label(): string
    {
        return match ($this) {
            self::Kilogram => 'كيلو',
            self::Bag => 'كيس',
        };
    }

    /** Short form after a number: "2.5 كغ". */
    public function symbol(): string
    {
        return match ($this) {
            self::Kilogram => 'كغ',
            self::Bag => 'كيس',
        };
    }

    /** After a price: "6.00 ₪ للكيلو". */
    public function perLabel(): string
    {
        return match ($this) {
            self::Kilogram => 'للكيلو',
            self::Bag => 'للكيس',
        };
    }
}
