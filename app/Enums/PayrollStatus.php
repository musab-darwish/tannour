<?php

namespace App\Enums;

/**
 * Where an approved payroll stands. A draft is never stored: it is worked
 * out each time it is looked at.
 */
enum PayrollStatus: string
{
    case Approved = 'approved';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'معتمد',
            self::Paid => 'مصروف',
            self::Cancelled => 'ملغى',
        };
    }

    /** Badge tone: approved waits to be paid. */
    public function tone(): string
    {
        return match ($this) {
            self::Approved => 'warning',
            self::Paid => 'success',
            self::Cancelled => 'danger',
        };
    }
}
