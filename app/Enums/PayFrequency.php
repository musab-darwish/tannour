<?php

namespace App\Enums;

/**
 * How often a worker is paid, whatever the wage is counted by: a monthly
 * wage may be paid weekly.
 */
enum PayFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'يومياً',
            self::Weekly => 'أسبوعياً',
            self::Monthly => 'شهرياً',
        };
    }
}
