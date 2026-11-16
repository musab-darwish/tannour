<?php

namespace Tests\Unit;

use App\Rules\Username;
use App\Rules\WeightList;
use Illuminate\Contracts\Validation\ValidationRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The project's own validation rules, value by value.
 */
class ValidationRulesTest extends TestCase
{
    /**
     * The messages a rule failed with, empty when the value passes.
     *
     * @return list<string>
     */
    private function failures(ValidationRule $rule, mixed $value): array
    {
        $messages = [];
        $rule->validate('field', $value, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        return $messages;
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function usernames(): array
    {
        return [
            'letters' => ['sami', true],
            'letters and digits' => ['cashier2', true],
            'dot, dash and underscore inside' => ['abu.khaled_1-a', true],
            'starts with a digit' => ['1sami', true],
            'exactly three' => ['abc', true],
            'exactly thirty' => [str_repeat('a', 30), true],
            'two characters' => ['ab', false],
            'thirty-one characters' => [str_repeat('a', 31), false],
            'capital letters' => ['Sami', false],
            'arabic letters' => ['سامي', false],
            'a space' => ['abu khaled', false],
            'starts with a dot' => ['.sami', false],
            'an at sign' => ['sami@bakery', false],
            'not a string' => [12345, false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('usernames')]
    public function test_a_username_is_lowercase_latin_letters_digits_and_a_few_marks(mixed $value, bool $passes): void
    {
        $this->assertSame($passes, $this->failures(new Username, $value) === []);
    }

    /**
     * @return array<string, array{mixed, ?string}>
     */
    public static function weightLists(): array
    {
        return [
            'the default buttons' => ['1,1.5,2,3', null],
            'spaces around commas' => ['1, 1.5 , 2', null],
            'a single button' => ['2', null],
            'grams' => ['0.25,0.5', null],
            'six buttons' => ['1,2,3,4,5,6', null],
            'up to one hundred kilos' => ['100', null],
            'seven buttons' => ['1,2,3,4,5,6,7', 'الحد الأقصى'],
            'the same weight twice' => ['1,1.0', 'لا يتكرر'],
            'zero' => ['0,1', 'أدخل الأوزان'],
            'above one hundred' => ['101', 'أدخل الأوزان'],
            'four decimals' => ['1.2345', 'أدخل الأوزان'],
            'a word' => ['one,two', 'أدخل الأوزان'],
            'an empty button' => ['1,,2', 'أدخل الأوزان'],
            'negative' => ['-1', 'أدخل الأوزان'],
            'not a string' => [[1, 2], 'أدخل الأوزان'],
        ];
    }

    #[DataProvider('weightLists')]
    public function test_quick_weight_buttons_are_one_to_six_different_weights(mixed $value, ?string $failsWith): void
    {
        $failures = $this->failures(new WeightList, $value);

        if ($failsWith === null) {
            $this->assertSame([], $failures);
        } else {
            $this->assertCount(1, $failures);
            $this->assertStringContainsString($failsWith, $failures[0]);
        }
    }
}
