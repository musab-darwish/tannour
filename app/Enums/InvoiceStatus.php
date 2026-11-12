<?php

namespace App\Enums;

/**
 * Where an invoice stands, a sale's or a supplier's bill (a purchase).
 * Kept on the record (not only worked out from its payments) so lists can
 * be filtered by it quickly.
 */
enum InvoiceStatus: string
{
    case Unpaid = 'unpaid';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'غير مدفوعة',
            self::PartiallyPaid => 'مدفوعة جزئياً',
            self::Paid => 'مدفوعة',
            self::Cancelled => 'ملغاة',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::Paid => 'success',
            self::PartiallyPaid => 'warning',
            self::Unpaid, self::Cancelled => 'danger',
        };
    }

    /**
     * The status that an amount paid out of a total gives.
     */
    public static function fromAmounts(string $paid, string $total): self
    {
        return match (true) {
            bccomp($paid, '0', 2) <= 0 && bccomp($total, '0', 2) > 0 => self::Unpaid,
            bccomp($paid, $total, 2) >= 0 => self::Paid,
            default => self::PartiallyPaid,
        };
    }
}
