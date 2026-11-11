<?php

namespace App\Enums;

/**
 * Money in (a payment) or money given back (a refund, part 2.12).
 */
enum PaymentKind: string
{
    case Payment = 'payment';
    case Refund = 'refund';

    public function label(): string
    {
        return match ($this) {
            self::Payment => 'دفعة',
            self::Refund => 'مردود',
        };
    }
}
