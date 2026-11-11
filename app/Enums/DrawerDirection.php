<?php

namespace App\Enums;

/**
 * Cash added to a shift's drawer, or taken out of it.
 */
enum DrawerDirection: string
{
    // Taking out comes first: it is the usual movement, shown first on the screen.
    case Out = 'out';
    case In = 'in';

    public function label(): string
    {
        return match ($this) {
            self::Out => 'سحب من الدرج',
            self::In => 'إضافة إلى الدرج',
        };
    }
}
