<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\DemoMode;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds, edits and switches transfer methods, for whoever manages the
 * settings (checked here). The changes reach the activity log through the
 * model itself.
 */
class TransferMethodService
{
    /**
     * Also used by the screen, so both check exactly the same thing.
     *
     * @return array{name: list<mixed>, account_holder: list<string>, account_number: list<string>}
     */
    public static function rules(?TransferMethod $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'max:50', Rule::unique('transfer_methods', 'name')->ignore($ignore)],
            'account_holder' => ['nullable', 'string', 'max:100'],
            // Digits, Latin letters (an IBAN), spaces and dashes.
            'account_number' => ['nullable', 'string', 'max:50', 'regex:/^[A-Z0-9][A-Z0-9 -]*$/'],
        ];
    }

    /**
     * "  بنك   فلسطين " → "بنك فلسطين", so spacing cannot create a duplicate.
     */
    public static function cleanText(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * "ps92 ٠٥٩٩" → "PS92 0599": one way of writing the same account.
     */
    public static function cleanNumber(string $value): string
    {
        return mb_strtoupper(self::cleanText(Numbers::normalizeDigits($value)));
    }

    public function create(User $by, string $name, string $accountHolder = '', string $accountNumber = ''): TransferMethod
    {
        Gate::forUser($by)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $attributes = $this->validated($name, $accountHolder, $accountNumber);

        return $this->guardingDuplicates(fn (): TransferMethod => TransferMethod::create($attributes));
    }

    /**
     * The account number is printed on institution invoices: whoever may
     * change it is checked here, not only by the screen.
     */
    public function update(User $by, TransferMethod $method, string $name, string $accountHolder, string $accountNumber): TransferMethod
    {
        Gate::forUser($by)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $attributes = $this->validated($name, $accountHolder, $accountNumber, $method);

        return $this->guardingDuplicates(function () use ($method, $attributes): TransferMethod {
            $method->update($attributes);

            return $method;
        });
    }

    public function setActive(User $by, TransferMethod $method, bool $active): TransferMethod
    {
        Gate::forUser($by)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $method->update(['is_active' => $active]);

        return $method;
    }

    /**
     * @return array{name: string, account_holder: ?string, account_number: ?string}
     */
    private function validated(string $name, string $accountHolder, string $accountNumber, ?TransferMethod $ignore = null): array
    {
        $input = [
            'name' => self::cleanText($name),
            'account_holder' => self::cleanText($accountHolder),
            'account_number' => self::cleanNumber($accountNumber),
        ];

        Validator::make($input, self::rules($ignore))->validate();

        return [
            'name' => $input['name'],
            'account_holder' => $input['account_holder'] === '' ? null : $input['account_holder'],
            'account_number' => $input['account_number'] === '' ? null : $input['account_number'],
        ];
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
