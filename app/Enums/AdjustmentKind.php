<?php

namespace App\Enums;

/**
 * Something taken off a worker's pay, or added to it, in the payroll
 * whose period covers its day.
 */
enum AdjustmentKind: string
{
    case Deduction = 'deduction';
    case Bonus = 'bonus';

    public function label(): string
    {
        return match ($this) {
            self::Deduction => 'خصم',
            self::Bonus => 'مكافأة',
        };
    }
}
