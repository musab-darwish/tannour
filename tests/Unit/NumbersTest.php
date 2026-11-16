<?php

namespace Tests\Unit;

use App\Support\Numbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Numbers typed by people, on phones with an Arabic or Persian keyboard,
 * become plain Western digits before anything checks or stores them.
 */
class NumbersTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function digits(): array
    {
        return [
            'arabic weight with arabic decimal mark' => ['٦٫٥', '6.5'],
            'persian digits' => ['۱۲۳', '123'],
            'arabic comma between weights' => ['١، ٢', '1, 2'],
            'western digits untouched' => ['12.75', '12.75'],
            'surrounding spaces trimmed' => ["  ٣  \t", '3'],
            'letters kept, so validation still refuses them' => ['abc٥', 'abc5'],
            'empty stays empty' => ['', ''],
        ];
    }

    #[DataProvider('digits')]
    public function test_arabic_and_persian_digits_become_western(string $typed, string $expected): void
    {
        $this->assertSame($expected, Numbers::normalizeDigits($typed));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function phones(): array
    {
        return [
            'dashes and spaces' => ['059-900 0001', '0599000001'],
            'arabic digits' => ['٠٥٩٩٠٠٠٠٠١', '0599000001'],
            'international form' => ['+970 599 000 001', '970599000001'],
            'letters only leaves nothing' => ['phone', ''],
        ];
    }

    #[DataProvider('phones')]
    public function test_a_phone_number_is_kept_as_its_digits_only(string $typed, string $expected): void
    {
        $this->assertSame($expected, Numbers::phoneDigits($typed));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function decimals(): array
    {
        return [
            'whole weight' => ['25.000', '25'],
            'half kilo' => ['1.500', '1.5'],
            'grams' => ['0.125', '0.125'],
            'zero' => ['0.000', '0'],
            'no decimal point keeps its zeros' => ['100', '100'],
            'negative' => ['-4.000', '-4'],
        ];
    }

    #[DataProvider('decimals')]
    public function test_trailing_zeros_of_a_stored_decimal_are_dropped(string $stored, string $expected): void
    {
        $this->assertSame($expected, Numbers::trimDecimal($stored));
    }

    public function test_a_number_in_arabic_text_is_wrapped_to_keep_its_sign_on_the_left(): void
    {
        $wrapped = Numbers::ltr('-4');

        $this->assertSame("\u{2066}-4\u{2069}", $wrapped);
        $this->assertStringContainsString('-4', "الفرق {$wrapped} كغ");
    }
}
