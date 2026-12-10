<?php

namespace App\Enums;

/**
 * Where an approved payroll stands. A draft is never stored: it is worked
 * out each time it is looked at.
 */
enum PayrollStatus: string
{
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'معتمد',
            self::Cancelled => 'ملغى',
        };
    }
}
