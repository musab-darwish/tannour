<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A comma-separated list of quick-weight buttons, like "1, 1.5, 2, 3":
 * between one and six different weights, each above zero and up to 100 kg.
 */
class WeightList implements ValidationRule
{
    public const int MAX_BUTTONS = 6;

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('أدخل الأوزان أرقاماً تفصل بينها فواصل، مثل: 1, 1.5, 2, 3');

            return;
        }

        $weights = array_map('trim', explode(',', $value));

        foreach ($weights as $weight) {
            $valid = preg_match('/^\d{1,3}(\.\d{1,3})?$/', $weight) === 1
                && bccomp($weight, '0', 3) > 0
                && bccomp($weight, '100', 3) <= 0;

            if (! $valid) {
                $fail('أدخل الأوزان أرقاماً تفصل بينها فواصل، مثل: 1, 1.5, 2, 3');

                return;
            }
        }

        if (count($weights) > self::MAX_BUTTONS) {
            $fail('الحد الأقصى '.self::MAX_BUTTONS.' أزرار.');

            return;
        }

        $normalized = array_map(fn (string $weight): string => bcadd($weight, '0', 3), $weights);

        if (count($normalized) !== count(array_unique($normalized))) {
            $fail('لا يتكرر الوزن نفسه في زرين.');
        }
    }
}
