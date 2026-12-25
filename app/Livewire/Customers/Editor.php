<?php

namespace App\Livewire\Customers;

use App\Enums\CustomerType;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\CustomerForm;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * One screen for both adding a customer and editing an existing one.
 */
class Editor extends Component
{
    use ShowsToasts;

    public CustomerForm $form;

    public function boot(): void
    {
        Gate::authorize(Permission::ManageCustomers->value);
    }

    public function mount(?Customer $customer = null): void
    {
        if ($customer?->exists) {
            $this->form->setCustomer($customer);

            return;
        }

        // "Add institution" from the list arrives with ?type=institution.
        $type = CustomerType::tryFrom((string) request()->query('type'));
        $this->form->type = ($type ?? CustomerType::Individual)->value;
    }

    public function save(CustomerService $customers): void
    {
        $isNew = $this->form->customer === null;

        $customer = $this->form->save($customers);

        $this->toastAfterRedirect($isNew
            ? "أُضيف {$customer->type->label()}: {$customer->name}."
            : "حُفظت بيانات {$customer->name}.");

        $this->redirectRoute('customers.index', navigate: true);
    }

    public function render(CustomerService $customers, SettingsService $settings): View
    {
        return view('livewire.customers.editor', [
            'defaultTerms' => $settings->get(SettingKey::DefaultPaymentTermsDays),
            'types' => CustomerType::cases(),
            'samePhone' => $customers->samePhone($this->form->phone, $this->form->customer),
            'typeLocked' => $this->form->customer?->hasLockedType() ?? false,
            'mayLimit' => Gate::allows(Permission::SetCreditLimits->value),
        ])->title(match (true) {
            $this->form->customer !== null => 'تعديل عميل',
            $this->form->isInstitution() => 'مؤسسة جديدة',
            default => 'عميل جديد',
        });
    }
}
