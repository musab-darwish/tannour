<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * A time of day typed by a person for something that has happened: 10:20,
 * on the latest day it can be. Today, or yesterday when that time has not
 * come yet today (a night shift, written up after midnight). Null when it
 * is not a time.
 */
final class TypedTime
{
    public static function latest(string $value): ?CarbonImmutable
    {
        $value = Numbers::normalizeDigits(trim($value));

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            return null;
        }

        $at = CarbonImmutable::now()->setTimeFromTimeString($value);

        return $at->gt(CarbonImmutable::now()) ? $at->subDay() : $at;
    }
}
