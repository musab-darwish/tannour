<?php

namespace App\Enums;

/**
 * Where a production batch stands.
 *
 *   pending ──> verified    (the monitor confirmed the quantities)
 *      ├──────> rejected    (the monitor refused it, with the reason)
 *      └──────> cancelled   (its recorder withdrew it, with the reason)
 *
 * Rejected and cancelled batches give their flour and materials back.
 */
enum ProductionBatchStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'بانتظار التأكيد',
            self::Verified => 'مؤكدة',
            self::Rejected => 'مرفوضة',
            self::Cancelled => 'ملغاة',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Verified => 'success',
            self::Rejected, self::Cancelled => 'danger',
        };
    }

    /** Its flour and materials are counted as used. */
    public function counts(): bool
    {
        return in_array($this, [self::Pending, self::Verified], true);
    }
}
