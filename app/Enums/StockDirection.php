<?php

namespace App\Enums;

/**
 * Stock coming in or going out.
 */
enum StockDirection: string
{
    case In = 'in';
    case Out = 'out';

    public function label(): string
    {
        return match ($this) {
            self::In => 'وارد',
            self::Out => 'صادر',
        };
    }
}
