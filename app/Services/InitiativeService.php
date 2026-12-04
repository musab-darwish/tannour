<?php

namespace App\Services;

use App\Enums\InitiativeDistribution;
use App\Enums\Permission;
use App\Models\Initiative;
use App\Models\Sponsor;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the sponsors and their initiatives: add and edit, never delete.
 * Whoever manages initiatives does it; the changes reach the activity log
 * through the models.
 */
class InitiativeService
{
    private const array ATTRIBUTES = [
        'sponsor_id' => 'الجهة الداعمة',
        'name' => 'الاسم',
        'contact' => 'بيانات التواصل',
        'starts_on' => 'تاريخ البداية',
        'ends_on' => 'تاريخ النهاية',
        'distribution' => 'طريقة التوزيع',
        'subsidized_price' => 'سعر الكيلو المدعوم',
        'per_person_limit_kg' => 'حد الشخص في اليوم',
    ];

    public function saveSponsor(User $by, ?Sponsor $sponsor, string $name, string $contact = ''): Sponsor
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        $attributes = ['name' => self::tidy($name), 'contact' => self::tidy($contact)];

        Validator::make($attributes, [
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('sponsors', 'name')->ignore($sponsor)],
            'contact' => ['nullable', 'string', 'max:150'],
        ], attributes: self::ATTRIBUTES)->validate();

        $sponsor ??= new Sponsor;
        $sponsor->fill([...$attributes, 'contact' => $attributes['contact'] === '' ? null : $attributes['contact']]);

        $this->guardingDuplicates(fn () => $sponsor->save());

        return $sponsor;
    }

    /**
     * @param  array<string, string>  $input  as typed: sponsor_id, name, starts_on, ends_on, distribution, subsidized_price, per_person_limit_kg
     */
    public function save(User $by, ?Initiative $initiative, array $input): Initiative
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        $isSold = InitiativeDistribution::tryFrom($input['distribution'])?->isSold() ?? false;

        $limit = Numbers::normalizeDigits(trim($input['per_person_limit_kg'] ?? ''));

        $attributes = [
            'sponsor_id' => $input['sponsor_id'],
            'name' => self::tidy($input['name']),
            'starts_on' => $input['starts_on'],
            'ends_on' => $input['ends_on'] === '' ? null : $input['ends_on'],
            'distribution' => $input['distribution'],
            // Bread that is given away has no price, whatever was left in the field.
            'subsidized_price' => $isSold ? Numbers::normalizeDigits(trim($input['subsidized_price'])) : null,
            'per_person_limit_kg' => $isSold && $limit !== '' ? $limit : null,
        ];

        Validator::make($attributes, [
            'sponsor_id' => ['required', 'integer', Rule::exists('sponsors', 'id')],
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('initiatives', 'name')->where('sponsor_id', $attributes['sponsor_id'])->ignore($initiative)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'distribution' => ['required', Rule::enum(InitiativeDistribution::class)],
            'subsidized_price' => $isSold ? ['required', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'gt:0'] : ['nullable'],
            'per_person_limit_kg' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,3})?$/', 'gt:0'],
        ], [
            'sponsor_id.required' => 'اختر الجهة الداعمة.',
            'ends_on.after_or_equal' => 'تاريخ النهاية قبل تاريخ البداية.',
            'subsidized_price.*' => 'اكتب سعر الكيلو المدعوم: رقم أكبر من صفر، بخانتين عشريتين على الأكثر.',
            'per_person_limit_kg.*' => 'الحد وزن بالكيلو أكبر من صفر، أو اتركه فارغاً بلا حد.',
        ], self::ATTRIBUTES)->validate();

        $initiative ??= new Initiative;
        // The log reads the sponsor's name: never from before the change.
        $initiative->unsetRelation('sponsor')->fill($attributes);

        $this->guardingDuplicates(fn () => $initiative->save());

        return $initiative;
    }

    /** "  جمعية   الأمل " → "جمعية الأمل", so spacing cannot create a duplicate. */
    private static function tidy(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Two people adding the same name at the same moment both pass the
     * check above; the database's unique index stops the second one.
     *
     * @param  callable(): mixed  $write
     */
    private function guardingDuplicates(callable $write): void
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => self::ATTRIBUTES['name']])]);
        }
    }
}
