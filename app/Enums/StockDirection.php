<?php

namespace App\Enums;

/**
 * Stock coming in or going out.
 */
enum StockDirection: string
{
    case In = 'in';
    case Out = 'out';
}
