<?php

namespace App\Support;

use App\Enums\SettingKey;
use App\Services\SettingsService;
use InvalidArgumentException;

/**
 * Formats amounts of money for display.
 *
 * Amounts arrive as decimal strings from the database ("1234567.5") and are
 * formatted as text — they never pass through a float, which could turn
 * 0.1 + 0.2 into 0.30000000000000004 or round large sums.
 */
class Money
{
    /**
     * "1234567.5" → "1,234,567.50". Two decimals, thousands separated by commas.
     * More than two decimals are rounded half away from zero (bcround).
     */
    public static function format(string|int $amount): string
    {
        $amount = trim((string) $amount);

        if (preg_match('/^-?\d+(\.\d+)?$/', $amount) !== 1) {
            throw new InvalidArgumentException("Not a decimal amount: [{$amount}]");
        }

        $rounded = bcround($amount, 2);

        // bcround keeps "-0.00" for tiny negatives; there is no negative zero in money.
        if (bccomp($rounded, '0', 2) === 0) {
            $rounded = '0.00';
        }

        $negative = str_starts_with($rounded, '-');
        [$whole, $fraction] = explode('.', ltrim($rounded, '-')) + [1 => '00'];

        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return ($negative ? '-' : '').$whole.'.'.str_pad($fraction, 2, '0');
    }

    /**
     * Round an amount to the nearest multiple of $step (half up), e.g. to
     * the smallest coin in circulation: 9.75 with a step of 0.10 → 9.80,
     * 9.74 → 9.70. Exact: the division and product stay in BCMath.
     */
    public static function roundToStep(string $amount, string $step): string
    {
        if (bccomp($step, '0', 2) <= 0) {
            throw new InvalidArgumentException("Not a rounding step: [{$step}]");
        }

        $steps = bcround(bcdiv($amount, $step, 10), 0);

        return bcmul($steps, $step, 2);
    }

    /**
     * The currency as the bakery chose to show it: ₪, شيكل or ش.
     */
    public static function symbol(): string
    {
        return app(SettingsService::class)->get(SettingKey::CurrencyDisplay);
    }

    /**
     * An amount with its currency, for plain text such as a toast: "6.50 ₪".
     */
    public static function display(string|int $amount): string
    {
        return self::format($amount).' '.self::symbol();
    }
}
