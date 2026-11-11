<?php

namespace App\Support;

/**
 * Small helpers for numbers typed by people. All work on text: a weight or
 * an amount never passes through a float.
 */
class Numbers
{
    /**
     * Phones with an Arabic keyboard type ٦٫٥ and ١، ٢ — read them as 6.5 and 1, 2.
     */
    public static function normalizeDigits(string $value): string
    {
        return strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '،' => ',',
        ]);
    }

    /**
     * "25.000" → "25", "1.500" → "1.5": how a stored decimal reads in a form.
     */
    public static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
