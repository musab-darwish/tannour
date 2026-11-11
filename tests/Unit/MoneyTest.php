<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    /**
     * @return array<string, array{string|int, string}>
     */
    public static function amounts(): array
    {
        return [
            'whole number' => ['17', '17.00'],
            'one decimal' => ['17.5', '17.50'],
            'thousands' => ['1234567.5', '1,234,567.50'],
            'exactly a thousand' => ['1000', '1,000.00'],
            'zero' => ['0', '0.00'],
            'negative' => ['-1250.75', '-1,250.75'],
            'integer input' => [42, '42.00'],
            'rounds half up' => ['2.345', '2.35'],
            'tiny negative is zero' => ['-0.001', '0.00'],
            'beyond float precision' => ['12345678901234567.89', '12,345,678,901,234,567.89'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_it_formats_amounts_without_floats(string|int $amount, string $expected): void
    {
        $this->assertSame($expected, Money::format($amount));
    }

    public function test_it_refuses_what_is_not_an_amount(): void
    {
        foreach (['', 'abc', '1,000', '1e3', '١٢'] as $notAnAmount) {
            try {
                Money::format($notAnAmount);
                $this->fail("Accepted [{$notAnAmount}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function roundings(): array
    {
        return [
            'up to the coin' => ['9.75', '0.10', '9.80'],
            'down to the coin' => ['9.74', '0.10', '9.70'],
            'already round' => ['9.70', '0.10', '9.70'],
            'to the agora (unchanged)' => ['9.75', '0.01', '9.75'],
            'half shekel, up' => ['9.75', '0.50', '10.00'],
            'half shekel, down' => ['9.74', '0.50', '9.50'],
            'whole shekel, half up' => ['12.50', '1.00', '13.00'],
            'whole shekel, down' => ['12.49', '1.00', '12.00'],
            'tiny amount to zero' => ['0.04', '0.10', '0.00'],
            'large amount' => ['123456.45', '0.10', '123456.50'],
        ];
    }

    #[DataProvider('roundings')]
    public function test_an_amount_is_rounded_to_the_nearest_step(string $amount, string $step, string $expected): void
    {
        $this->assertSame($expected, Money::roundToStep($amount, $step));
    }

    public function test_a_zero_step_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::roundToStep('9.75', '0');
    }
}
