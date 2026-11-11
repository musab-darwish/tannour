<?php

namespace App\Services;

use App\Models\TransferMethod;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds, renames and switches transfer methods. The changes reach the
 * activity log through the model itself.
 */
class TransferMethodService
{
    /**
     * Also used by the screen, so both check exactly the same thing.
     *
     * @return list<mixed>
     */
    public static function nameRules(?TransferMethod $ignore = null): array
    {
        return ['required', 'string', 'max:50', Rule::unique('transfer_methods', 'name')->ignore($ignore)];
    }

    /**
     * "  بنك   فلسطين " → "بنك فلسطين", so spacing cannot create a duplicate.
     */
    public static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    public function create(string $name): TransferMethod
    {
        $name = $this->validatedName($name);

        return $this->guardingDuplicates(fn (): TransferMethod => TransferMethod::create(['name' => $name]));
    }

    public function rename(TransferMethod $method, string $name): TransferMethod
    {
        $name = $this->validatedName($name, $method);

        return $this->guardingDuplicates(function () use ($method, $name): TransferMethod {
            $method->update(['name' => $name]);

            return $method;
        });
    }

    public function setActive(TransferMethod $method, bool $active): TransferMethod
    {
        $method->update(['is_active' => $active]);

        return $method;
    }

    private function validatedName(string $name, ?TransferMethod $ignore = null): string
    {
        $name = self::cleanName($name);

        Validator::make(['name' => $name], ['name' => self::nameRules($ignore)])->validate();

        return $name;
    }

    /**
     * Two people adding the same name at the same moment both pass the
     * check above; the database's unique index stops the second one.
     *
     * @param  callable(): TransferMethod  $write
     */
    private function guardingDuplicates(callable $write): TransferMethod
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => 'اسم الطريقة'])]);
        }
    }
}
