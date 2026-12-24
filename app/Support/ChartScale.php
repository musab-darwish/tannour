<?php

namespace App\Support;

/**
 * The value axis of a chart: a top that is a round number a little above
 * the largest value, the ticks up to it, and where a value sits on it as
 * a percent of the height. In BCMath like every amount, so a chart never
 * shows a value the figures beside it don't.
 */
final class ChartScale
{
    /** The steps a tick may go up by, smallest first. */
    private const array STEPS = [
        '0.1', '0.2', '0.25', '0.5', '1', '2', '2.5', '5', '10', '20', '25', '50',
        '100', '200', '250', '500', '1000', '2000', '2500', '5000', '10000', '20000', '25000', '50000', '100000',
    ];

    /**
     * @param  list<string>  $ticks  from zero to the top
     */
    private function __construct(public readonly string $top, public readonly array $ticks) {}

    /**
     * The smallest round step that reaches the largest value in at most
     * that many ticks above zero.
     *
     * @param  list<?string>  $values
     */
    public static function for(array $values, int $steps = 4): self
    {
        $largest = array_reduce($values, fn (string $max, ?string $value): string => $value !== null && bccomp($value, $max, 4) > 0 ? $value : $max, '0');
        $step = self::STEPS[array_key_last(self::STEPS)];

        foreach (self::STEPS as $candidate) {
            if (bccomp(bcmul($candidate, (string) $steps, 4), $largest, 4) >= 0) {
                $step = $candidate;

                break;
            }
        }

        $count = max(1, (int) bcdiv($largest, $step, 0) + (bccomp(bcmod($largest, $step, 4), '0', 4) > 0 ? 1 : 0));
        $ticks = array_map(fn (int $index): string => bcmul($step, (string) $index, 2), range(0, $count));

        return new self($ticks[array_key_last($ticks)], $ticks);
    }

    /** Where a value sits, as a percent of the axis' height. */
    public function percent(string $value): string
    {
        return bcmul(bcdiv($value, $this->top, 6), '100', 2);
    }

    /** A tick as the axis shows it: 1,000 and 2.5, never 1000.00. */
    public static function label(string $tick): string
    {
        $whole = bcadd($tick, '0', 0);

        return bccomp($whole, $tick, 2) === 0
            ? number_format((int) $whole)
            : Numbers::trimDecimal($tick);
    }
}
