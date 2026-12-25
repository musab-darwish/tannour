<?php

namespace App\Livewire\Forms;

use App\Enums\CustomerType;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Support\Numbers;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Form;

/**
 * The fields of the create/edit customer screen.
 */
class CustomerForm extends Form
{
    /** The customer being edited (null for a new one). Only the server sets it. */
    #[Locked]
    public ?Customer $customer = null;

    public string $type = 'individual';

    public string $name = '';

    public string $phone = '';

    public string $contact_person = '';

    public string $address = '';

    public string $notes = '';

    /** Empty: the bakery's default. */
    public string $payment_terms_days = '';

    /** Empty: no limit. Only whoever may set debt limits changes it. */
    public string $credit_limit = '';

    public function setCustomer(Customer $customer): void
    {
        $this->customer = $customer;
        $this->type = $customer->type->value;
        $this->name = $customer->name;
        $this->phone = $customer->phone;
        $this->contact_person = (string) $customer->contact_person;
        $this->address = (string) $customer->address;
        $this->notes = (string) $customer->notes;
        $this->payment_terms_days = (string) $customer->payment_terms_days;
        $this->credit_limit = Numbers::trimDecimal((string) $customer->credit_limit);
    }

    public function isInstitution(): bool
    {
        return $this->type === CustomerType::Institution->value;
    }

    public function save(CustomerService $customers): Customer
    {
        $input = CustomerService::clean($this->all());

        // Show the tidied values in the form, then check them.
        foreach ($input as $field => $value) {
            if (property_exists($this, $field) && is_string($value)) {
                $this->{$field} = $value;
            }
        }

        $this->validate(CustomerService::rules(), CustomerService::messages());

        try {
            return $customers->save(auth()->user(), $this->customer, $input);
        } catch (ValidationException $exception) {
            // A rule only the service knows (the type locked by an invoice):
            // put its message under this form's fields.
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ["form.{$field}" => $messages])
                ->all());
        }
    }
}
