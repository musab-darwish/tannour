<?php

namespace App\Enums;

/**
 * The numbering series. Each one counts on its own; invoices are a single
 * series for every kind of invoice, with no yearly restart.
 */
enum SequenceName: string
{
    case Invoices = 'invoices';

    public function label(): string
    {
        return match ($this) {
            self::Invoices => 'ترقيم الفواتير',
        };
    }
}
