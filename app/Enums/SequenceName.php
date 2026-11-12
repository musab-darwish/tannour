<?php

namespace App\Enums;

/**
 * The numbering series. Each one counts on its own; invoices are a single
 * series for every kind of invoice, with no yearly restart.
 */
enum SequenceName: string
{
    case Invoices = 'invoices';
    case FlourReceipts = 'flour_receipts';
    case Purchases = 'purchases';

    public function label(): string
    {
        return match ($this) {
            self::Invoices => 'ترقيم الفواتير',
            self::FlourReceipts => 'ترقيم إيصالات الطحين',
            self::Purchases => 'ترقيم المشتريات',
        };
    }
}
