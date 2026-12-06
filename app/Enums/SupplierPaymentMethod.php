<?php

namespace App\Enums;

/**
 * Where money paid out came from: to a supplier, or for an expense.
 */
enum SupplierPaymentMethod: string
{
    /** Out of a shift's drawer: that shift's expected cash goes down. */
    case DrawerCash = 'drawer_cash';

    /** Cash from outside the drawer: the owner paid from their pocket. */
    case OtherCash = 'other_cash';

    /** A transfer, with its number. */
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::DrawerCash => 'نقداً من درج وردية',
            self::OtherCash => 'نقداً من خارج الدرج',
            self::Transfer => 'تحويل',
        };
    }
}
