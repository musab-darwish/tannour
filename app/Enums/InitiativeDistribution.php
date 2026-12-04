<?php

namespace App\Enums;

/**
 * How an initiative's bread reaches people.
 */
enum InitiativeDistribution: string
{
    case Free = 'free';
    case Subsidized = 'subsidized';
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::Free => 'توزيع مجاني',
            self::Subsidized => 'بيع مدعوم',
            self::Mixed => 'مجاني ومدعوم',
        };
    }

    /** Some of it is given out for free. */
    public function isGiven(): bool
    {
        return $this !== self::Subsidized;
    }

    /** Some of it is sold, so the initiative has a price of its own. */
    public function isSold(): bool
    {
        return $this !== self::Free;
    }
}
