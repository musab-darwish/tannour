<?php

namespace App\Services;

use App\Enums\CustomerType;
use App\Enums\Permission;
use App\Models\Customer;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates, edits and archives customers, for whoever manages customers
 * (checked here). Changes reach the activity log through the model itself.
 */
class CustomerService
{
    /**
     * Also used by the screen, so both check exactly the same thing.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CustomerType::class)],
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'digits_between:9,15'],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Days to pay a delivery; empty means the bakery's default, zero means on the day.
            'payment_terms_days' => ['nullable', 'regex:/^\d{1,3}$/', 'integer', 'min:0', 'max:365'],
        ];
    }

    /**
     * The same input, tidied: single spaces, the phone and the payment
     * terms as Western digits, and the institution-only fields emptied for
     * an individual.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function clean(array $input): array
    {
        $text = fn (mixed $value): mixed => is_string($value) ? trim((string) preg_replace('/[ \t]+/u', ' ', $value)) : $value;

        $clean = [
            'type' => $input['type'] ?? null,
            'name' => $text($input['name'] ?? ''),
            'phone' => is_string($input['phone'] ?? null) ? Numbers::phoneDigits($input['phone']) : ($input['phone'] ?? null),
            'contact_person' => $text($input['contact_person'] ?? ''),
            'address' => $text($input['address'] ?? ''),
            'notes' => is_string($input['notes'] ?? null) ? trim($input['notes']) : ($input['notes'] ?? null),
            'payment_terms_days' => is_string($input['payment_terms_days'] ?? null) ? Numbers::normalizeDigits($input['payment_terms_days']) : ($input['payment_terms_days'] ?? ''),
        ];

        if (($clean['type'] ?? null) !== CustomerType::Institution->value) {
            $clean['contact_person'] = '';
            $clean['address'] = '';
            $clean['payment_terms_days'] = '';
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function save(User $by, ?Customer $customer, array $input): Customer
    {
        Gate::forUser($by)->authorize(Permission::ManageCustomers->value);

        $data = self::clean($input);

        Validator::make($data, self::rules())->validate();

        $attributes = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $data);

        if ($customer) {
            return DB::transaction(function () use ($customer, $attributes): Customer {
                // Locked so an invoice issued at this moment cannot slip in between.
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

                if ($attributes['type'] !== $customer->type->value && $customer->hasLockedType()) {
                    throw ValidationException::withMessages([
                        'type' => "لا يتغير نوع {$customer->name} بعد صدور أول فاتورة له.",
                    ]);
                }

                $customer->update($attributes);

                return $customer;
            });
        }

        return Customer::create($attributes);
    }

    public function setActive(User $by, Customer $customer, bool $active): Customer
    {
        Gate::forUser($by)->authorize(Permission::ManageCustomers->value);

        $customer->update(['is_active' => $active]);

        return $customer;
    }

    /**
     * Other customers with the same phone. Not an error — relatives may
     * share one — but usually the same person entered twice.
     *
     * @return Collection<int, Customer>
     */
    public function samePhone(string $phone, ?Customer $except = null): Collection
    {
        $digits = Numbers::phoneDigits($phone);

        if (strlen($digits) < 9) {
            return collect();
        }

        return Customer::query()
            ->where('phone', $digits)
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->limit(3)
            ->get();
    }
}
