<?php

namespace App\Enums;

/**
 * Whether the money is known to have arrived.
 *
 * Cash, and a transfer the cashier saw arrive in the bank app, are
 * confirmed at once. A transfer nobody has checked yet (an institution
 * says it paid) waits for someone with the "confirm transfers" permission,
 * and counts toward nothing until then. A transfer that never arrives is
 * rejected, with a reason: it stays, its number stays taken, and it holds
 * nothing of its invoices any more.
 */
enum PaymentStatus: string
{
    case Confirmed = 'confirmed';
    case Pending = 'pending';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'مؤكدة',
            self::Pending => 'بانتظار التأكيد',
            self::Rejected => 'مرفوضة',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Confirmed => 'success',
            self::Pending => 'warning',
            self::Rejected => 'danger',
        };
    }
}
