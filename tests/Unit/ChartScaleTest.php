<?php

namespace Tests\Unit;

use App\Support\ChartScale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChartScaleTest extends TestCase
{
    /**
     * @return array<string, array{list<?string>, list<string>}>
     */
    public static function axes(): array
    {
        return [
            'a day of sales' => [['2730.50', '1200.00'], ['0.00', '1000.00', '2000.00', '3000.00']],
            'exactly on a tick' => [['2000.00'], ['0.00', '500.00', '1000.00', '1500.00', '2000.00']],
            'the cost of a kilo' => [['6.1000', '3.8400', null], ['0.00', '2.00', '4.00', '6.00', '8.00']],
            'small amounts' => [['0.30'], ['0.00', '0.10', '0.20', '0.30']],
            'nothing yet' => [['0.00', null], ['0.00', '0.10']],
        ];
    }

    /**
     * @param  list<?string>  $values
     * @param  list<string>  $ticks
     */
    #[DataProvider('axes')]
    public function test_the_axis_rises_in_round_steps_just_past_the_largest_value(array $values, array $ticks): void
    {
        $scale = ChartScale::for($values);

        $this->assertSame($ticks, $scale->ticks);
        $this->assertSame($ticks[array_key_last($ticks)], $scale->top);
    }

    public function test_a_value_sits_at_its_share_of_the_height(): void
    {
        $scale = ChartScale::for(['2730.50']);

        $this->assertSame('91.01', $scale->percent('2730.50'));
        $this->assertSame('0.00', $scale->percent('0.00'));
        $this->assertSame('100.00', $scale->percent('3000.00'));
    }

    public function test_ticks_read_as_round_numbers(): void
    {
        $this->assertSame('1,000', ChartScale::label('1000.00'));
        $this->assertSame('0', ChartScale::label('0.00'));
        $this->assertSame('2.5', ChartScale::label('2.50'));
    }
}
