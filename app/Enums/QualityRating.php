<?php

namespace App\Enums;

/**
 * How the bread of a batch came out, as the monitor judged it: color,
 * baked through, size. A bad rating always carries a note saying why.
 */
enum QualityRating: string
{
    case Good = 'good';
    case Acceptable = 'acceptable';
    case Bad = 'bad';

    public function label(): string
    {
        return match ($this) {
            self::Good => 'جيد',
            self::Acceptable => 'مقبول',
            self::Bad => 'سيئ',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::Good => 'success',
            self::Acceptable => 'warning',
            self::Bad => 'danger',
        };
    }
}
