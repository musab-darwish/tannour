<?php

namespace App\Support;

/**
 * Counting things in Arabic, where the word changes with the number:
 * فاتورة واحدة، فاتورتان، 3 فواتير، 11 فاتورة. One place for the rule, as
 * Money is for amounts.
 */
class Arabic
{
    /**
     * $count with the right form of the word. One and two have words of
     * their own ($one, $two: write them in the case the sentence needs,
     * e.g. يومين after من). Then the last two digits decide: 3–10 take the
     * plural ($few), 11–99 the singular in the accusative ($many, e.g.
     * طلباً), and 100, 101, 102, 200... the singular without the alif,
     * on the noun and on its adjectives alike (100 كيس كامل). So $many
     * holds the noun and what agrees with it, not an adverb like غداً.
     * Zero is the caller's to say ("لا فواتير").
     */
    public static function count(int $count, string $one, string $two, string $few, string $many): string
    {
        if ($count === 1) {
            return $one;
        }

        if ($count === 2) {
            return $two;
        }

        $lastTwo = $count % 100;

        return match (true) {
            $lastTwo >= 3 && $lastTwo <= 10 => "{$count} {$few}",
            $lastTwo >= 11 => "{$count} {$many}",
            default => $count.' '.preg_replace('/(?:اً|ًا)(?=[\s،.]|$)/u', '', $many),
        };
    }

    /**
     * Hours worked, from a stored decimal: "8 ساعات", "ساعتان", "7.5 ساعة".
     * A part of an hour reads with the singular.
     */
    public static function hours(string $hours): string
    {
        $hours = Numbers::trimDecimal($hours);

        return ctype_digit($hours)
            ? self::count((int) $hours, 'ساعة واحدة', 'ساعتان', 'ساعات', 'ساعة')
            : $hours.' ساعة';
    }
}
