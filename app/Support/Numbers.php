<?php

namespace App\Support;

/**
 * Small helpers for numbers typed by people. All work on text: a weight or
 * an amount never passes through a float.
 */
class Numbers
{
    /**
     * Phones with an Arabic keyboard type ٦٫٥ and ١، ٢ — read them as 6.5
     * and 1, 2. Some keyboards use the Persian forms (۶) instead.
     */
    public static function normalizeDigits(string $value): string
    {
        return strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '،' => ',',
        ]);
    }

    /**
     * "059-900 0001" and "٠٥٩٩٠٠٠٠٠١" → "0599000001": a phone number as digits only.
     */
    public static function phoneDigits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', self::normalizeDigits($value));
    }

    /**
     * "25.000" → "25", "1.500" → "1.5": how a stored decimal reads in a form.
     */
    public static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * A number kept left to right inside Arabic plain text (a toast): wrapped
     * in Unicode isolate marks (LRI … PDI), so "-4" never reads "4-". In
     * HTML, a <span dir="ltr"> does the same.
     */
    public static function ltr(string $value): string
    {
        return "\u{2066}{$value}\u{2069}";
    }
}
