<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A time of day typed by a person for something that has happened: 10:20,
 * on the latest day it can be. Today, or yesterday when that time has not
 * come yet today (a night shift, written up after midnight). Or counted
 * back from another moment, for something that came before it. Null when
 * it is not a time.
 */
final class TypedTime
{
    public static function latest(string $value, ?CarbonInterface $until = null): ?CarbonImmutable
    {
        $value = Numbers::normalizeDigits(trim($value));

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            return null;
        }

        $until = CarbonImmutable::instance($until ?? now());
        $at = $until->setTimeFromTimeString($value);

        return $at->gt($until) ? $at->subDay() : $at;
    }
}
