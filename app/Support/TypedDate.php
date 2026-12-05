<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * A date from the address bar, read as untrusted: midnight of that day in
 * the bakery's time zone, or null when it is not a real date.
 */
final class TypedDate
{
    public static function parse(?string $value): ?CarbonImmutable
    {
        $value = Numbers::normalizeDigits((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

        // createFromFormat rolls "2026-02-30" into March: only a date that reads back the same is real.
        return $date !== null && $date->format('Y-m-d') === $value ? $date : null;
    }
}
