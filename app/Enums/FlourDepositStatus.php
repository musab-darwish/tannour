<?php

namespace App\Enums;

/**
 * Where a customer's flour deposit stands.
 *
 *   pending ─┬─> rejected                  (flour handed back, nothing paid)
 *            └─> accepted ──> active ──> closed   (paid, then drawn down to zero)
 *   pending or accepted or active ──> cancelled   (active only while nothing was withdrawn)
 */
enum FlourDepositStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Accepted = 'accepted';
    case Active = 'active';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'بانتظار الفحص',
            self::Rejected => 'مرفوض',
            self::Accepted => 'مقبول بانتظار الدفع',
            self::Active => 'فعّال',
            self::Closed => 'مغلق',
            self::Cancelled => 'ملغى',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::Pending, self::Accepted => 'warning',
            self::Active => 'success',
            self::Rejected, self::Cancelled => 'danger',
            self::Closed => 'neutral',
        };
    }

    /**
     * No more bread moves: rejected and cancelled for good; closed until a
     * wrong last withdrawal is corrected.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Rejected, self::Closed, self::Cancelled], true);
    }
}
