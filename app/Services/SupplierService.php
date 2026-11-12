<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the list of suppliers: add, edit, archive and bring back. Never
 * delete: purchases and payments point to them. Whoever manages purchases
 * does it; the changes reach the activity log through the model.
 *
 * The phone is optional (the shop next door may have none) and stored as
 * digits only.
 */
class SupplierService
{
    /**
     * Also used by the screen, so both check exactly the same thing.
     *
     * @return array{name: list<mixed>, phone: list<string>}
     */
    public static function rules(?Supplier $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('suppliers', 'name')->ignore($ignore)],
            'phone' => ['nullable', 'string', 'digits_between:7,15'],
        ];
    }

    /**
     * "  مطحنة   القدس " → "مطحنة القدس", so spacing cannot create a duplicate.
     */
    public static function cleanName(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    public function create(User $by, string $name, string $phone = ''): Supplier
    {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        $attributes = $this->validated($name, $phone);

        return $this->guardingDuplicates(fn (): Supplier => Supplier::create($attributes));
    }

    public function update(User $by, Supplier $supplier, string $name, string $phone): Supplier
    {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        $attributes = $this->validated($name, $phone, $supplier);

        return $this->guardingDuplicates(function () use ($supplier, $attributes): Supplier {
            $supplier->update($attributes);

            return $supplier;
        });
    }

    /** Archived suppliers leave the purchase screens; their history stays. */
    public function setActive(User $by, Supplier $supplier, bool $active): Supplier
    {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        $supplier->update(['is_active' => $active]);

        return $supplier;
    }

    /**
     * @return array{name: string, phone: ?string}
     */
    private function validated(string $name, string $phone, ?Supplier $ignore = null): array
    {
        $digits = Numbers::phoneDigits($phone);

        $input = [
            'name' => self::cleanName($name),
            // Letters with no digits stay as typed, so they fail the rule instead of vanishing.
            'phone' => trim($phone) === '' ? null : ($digits !== '' ? $digits : trim($phone)),
        ];

        Validator::make($input, self::rules($ignore), attributes: ['name' => 'اسم المورد', 'phone' => 'الجوال'])->validate();

        return $input;
    }

    /**
     * Two people adding the same name at the same moment both pass the
     * check above; the database's unique index stops the second one.
     *
     * @param  callable(): Supplier  $write
     */
    private function guardingDuplicates(callable $write): Supplier
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => 'اسم المورد'])]);
        }
    }
}
