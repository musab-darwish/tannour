<?php

namespace App\Enums;

/**
 * The three ways the bakery invoices. One numbering series covers them all.
 */
enum InvoiceType: string
{
    /** Over the counter: an individual, paid in full at once. */
    case Direct = 'direct';

    /** To an institution, which may pay later or in instalments. */
    case Institution = 'institution';

    /** The baking fee of the flour service. */
    case FlourService = 'flour_service';

    public function label(): string
    {
        return match ($this) {
            self::Direct => 'بيع مباشر',
            self::Institution => 'مؤسسة',
            self::FlourService => 'خدمة طحين',
        };
    }
}
