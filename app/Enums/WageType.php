<?php

namespace App\Enums;

/**
 * What a worker's wage is counted by.
 */
enum WageType: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Hourly = 'hourly';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'يومي',
            self::Weekly => 'أسبوعي',
            self::Monthly => 'شهري',
            self::Hourly => 'بالساعة',
        };
    }

    /** "لليوم": what follows an amount ("50.00 ₪ لليوم"). */
    public function per(): string
    {
        return match ($this) {
            self::Daily => 'لليوم',
            self::Weekly => 'للأسبوع',
            self::Monthly => 'للشهر',
            self::Hourly => 'للساعة',
        };
    }
}
