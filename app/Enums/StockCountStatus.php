<?php

namespace App\Enums;

/**
 * Where a stock count stands.
 *
 *   draft ──> submitted ──> approved   (the adjustments are made, 4.10)
 *     │            └──────> rejected   (with the reason)
 *     └──> cancelled                    (abandoned, with the reason)
 */
enum StockCountStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'قيد العدّ',
            self::Submitted => 'بانتظار الاعتماد',
            self::Approved => 'معتمد',
            self::Rejected => 'مرفوض',
            self::Cancelled => 'ملغى',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::Draft, self::Submitted => 'warning',
            self::Approved => 'success',
            self::Rejected, self::Cancelled => 'danger',
        };
    }

    /** Still open: no other count may start. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Submitted], true);
    }
}
