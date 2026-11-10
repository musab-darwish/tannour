<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The shape of a sign-in name: lowercase Latin letters, digits, dot, dash
 * and underscore, 3 to 30 characters, starting with a letter or digit.
 * Easy to type on any keyboard without switching language.
 */
class Username implements ValidationRule
{
    public const string PATTERN = '/^[a-z0-9][a-z0-9._-]{2,29}$/';

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            $fail('اسم المستخدم: حروف إنجليزية صغيرة وأرقام فقط، من 3 إلى 30 خانة.');
        }
    }
}
