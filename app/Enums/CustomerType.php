<?php

namespace App\Enums;

/**
 * The two kinds of customer, which follow different payment rules:
 * an individual always pays in full, only an institution may owe.
 */
enum CustomerType: string
{
    case Individual = 'individual';
    case Institution = 'institution';

    public function label(): string
    {
        return match ($this) {
            self::Individual => 'فرد',
            self::Institution => 'مؤسسة',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::Individual => 'الأفراد',
            self::Institution => 'المؤسسات',
        };
    }
}
