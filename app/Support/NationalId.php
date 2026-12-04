<?php

namespace App\Support;

/**
 * A Palestinian ID number: nine digits, the last one a check on the others
 * (the Luhn sum), which catches a wrong digit.
 */
final class NationalId
{
    public static function isValid(string $id): bool
    {
        if (preg_match('/^\d{9}$/', $id) !== 1 || (int) $id === 0) {
            return false;
        }

        $sum = 0;

        foreach (str_split($id) as $place => $digit) {
            $value = (int) $digit * ($place % 2 + 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }
}
