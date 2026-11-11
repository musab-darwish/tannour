<?php

namespace App\Enums;

/**
 * Whether the money is known to have arrived.
 *
 * Cash, and a transfer the cashier saw arrive in the bank app, are
 * confirmed at once. A transfer nobody has checked yet (an institution
 * says it paid) waits for someone with the "confirm transfers" permission,
 * and counts toward nothing until then.
 */
enum PaymentStatus: string
{
    case Confirmed = 'confirmed';
    case Pending = 'pending';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'مؤكدة',
            self::Pending => 'بانتظار التأكيد',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Confirmed => 'success',
            self::Pending => 'warning',
        };
    }
}
