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
}
