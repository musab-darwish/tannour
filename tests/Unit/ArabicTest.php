<?php

namespace Tests\Unit;

use App\Support\Arabic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Counted words read the way an Arabic speaker would say them: the word
 * follows the number's last two digits, not the number itself.
 */
class ArabicTest extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function orders(): array
    {
        return [
            'one has its own word' => [1, 'طلب واحد'],
            'two has its own word' => [2, 'طلبان'],
            'three takes the plural' => [3, '3 طلبات'],
            'ten still the plural' => [10, '10 طلبات'],
            'eleven the singular, accusative' => [11, '11 طلباً'],
            'ninety-nine the same' => [99, '99 طلباً'],
            'a hundred without the alif' => [100, '100 طلب'],
            'a hundred and two the same' => [102, '102 طلب'],
            'a hundred and three the plural again' => [103, '103 طلبات'],
            'a hundred and eleven the accusative again' => [111, '111 طلباً'],
            'a thousand without the alif' => [1000, '1000 طلب'],
        ];
    }

    #[DataProvider('orders')]
    public function test_the_word_follows_the_last_two_digits(int $count, string $expected): void
    {
        $this->assertSame($expected, Arabic::count($count, 'طلب واحد', 'طلبان', 'طلبات', 'طلباً'));
    }

    public function test_a_feminine_word_has_no_alif_to_drop(): void
    {
        $this->assertSame('12 فاتورة', Arabic::count(12, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة'));
        $this->assertSame('200 فاتورة', Arabic::count(200, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة'));
    }

    public function test_the_alif_goes_from_the_noun_and_its_adjective(): void
    {
        $this->assertSame('12 كيساً كاملاً', Arabic::count(12, 'كيس واحد كامل', 'كيسين كاملين', 'أكياس كاملة', 'كيساً كاملاً'));
        $this->assertSame('100 كيس كامل', Arabic::count(100, 'كيس واحد كامل', 'كيسين كاملين', 'أكياس كاملة', 'كيساً كاملاً'));
        $this->assertSame('100 مسير معتمد لم يُصرف بعد، صافيها', Arabic::count(100, '', '', '', 'مسيراً معتمداً لم يُصرف بعد، صافيها'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hours(): array
    {
        return [
            'one hour' => ['1.00', 'ساعة واحدة'],
            'two hours' => ['2.00', 'ساعتان'],
            'eight hours, the plural' => ['8.00', '8 ساعات'],
            'forty-six hours, the singular' => ['46.00', '46 ساعة'],
            'a part of an hour, the singular' => ['7.50', '7.5 ساعة'],
            'half an hour' => ['0.50', '0.5 ساعة'],
        ];
    }

    #[DataProvider('hours')]
    public function test_hours_from_a_stored_decimal(string $hours, string $expected): void
    {
        $this->assertSame($expected, Arabic::hours($hours));
    }
}
