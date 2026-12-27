<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A time of day typed by a person for something that has happened: 10:20,
 * on the latest day it can be. Today, or yesterday when that time has not
 * come yet today (a night shift, written up after midnight). Or counted
 * back from another moment, for something that came before it. Or on a
 * working day the person named, when that hour may have come more than
 * once since. Null when it is not a time.
 */
final class TypedTime
{
    public static function latest(string $value, ?CarbonInterface $until = null): ?CarbonImmutable
    {
        $value = self::read($value);

        if ($value === null) {
            return null;
        }

        $until = CarbonImmutable::instance($until ?? now());
        $at = $until->setTimeFromTimeString($value);

        return $at->gt($until) ? $at->subDay() : $at;
    }

    /** On the working day of that date: 00:10 comes after its 23:50, on the next date. */
    public static function onWorkDay(string $value, CarbonInterface $day): ?CarbonImmutable
    {
        $value = self::read($value);

        if ($value === null) {
            return null;
        }

        $at = CarbonImmutable::instance($day)->setTimeFromTimeString($value);

        return $at->lt(WorkDay::start($day)) ? $at->addDay() : $at;
    }

    private static function read(string $value): ?string
    {
        $value = Numbers::normalizeDigits(trim($value));

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }
}
