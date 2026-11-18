<?php

namespace App\Livewire\Customers;

use App\Enums\CustomerType;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Customer;
use App\Services\CustomerService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Customers, newest first, with search and filters kept in the address bar.
 * Everything read from the address bar is treated as untrusted input.
 */
#[Title('العملاء')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 20;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'type', except: '')]
    public string $type = '';

    #[Url(as: 'archived', except: false)]
    public bool $showArchived = false;

    public function boot(): void
    {
        Gate::authorize(Permission::ManageCustomers->value);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'type', 'showArchived'], true)) {
            $this->resetPage();
        }
    }

    public function setActive(int $id, bool $active, CustomerService $customers): void
    {
        $customer = Customer::findOrFail($id);

        $customers->setActive(auth()->user(), $customer, $active);

        $this->toast($active ? "أُعيد {$customer->name} إلى القائمة." : "أُرشف {$customer->name}.");
    }

    public function render(): View
    {
        $type = CustomerType::tryFrom($this->type);

        return view('livewire.customers.index', [
            'customers' => Customer::query()
                ->search($this->search)
                ->when($type, fn ($query) => $query->where('type', $type))
                ->when(! $this->showArchived, fn ($query) => $query->active())
                ->latest('id')
                ->paginate(self::PER_PAGE),
            'types' => CustomerType::cases(),
            'canTakePayments' => Gate::allows(Permission::RecordPayments->value),
            'filtering' => trim($this->search) !== '' || $type !== null,
        ]);
    }
}
