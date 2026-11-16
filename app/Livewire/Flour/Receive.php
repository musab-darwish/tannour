<?php

namespace App\Livewire\Flour;

use App\Enums\CustomerType;
use App\Enums\FlourPricingMode;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Services\FlourService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Weighing in a customer's flour: find the customer (by phone, usually) or
 * add them here, type the weight, choose by the kilo or by the bag, save.
 * The deposit then waits for inspection on its own page.
 */
#[Title('استلام طحين')]
class Receive extends Component
{
    use ShowsToasts;

    public string $customerSearch = '';

    /** The chosen customer. Only the server sets it, from a search result. */
    #[Locked]
    public ?int $customerId = null;

    public bool $addingCustomer = false;

    public string $newName = '';

    public string $newPhone = '';

    /** Kilos, kept as text: a weight never passes through a float. */
    public string $flourKg = '';

    public string $pricingMode = 'kg';

    public string $bagsCount = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageFlourDeposits->value);
    }

    public function chooseCustomer(int $id): void
    {
        $customer = Customer::query()->active()->find($id);

        if ($customer !== null) {
            $this->customerId = $customer->id;
            $this->reset('customerSearch', 'addingCustomer', 'newName', 'newPhone');
            $this->resetValidation('customer');
        }
    }

    public function changeCustomer(): void
    {
        $this->customerId = null;
    }

    /**
     * Not found: add them right here. The phone typed in the search is
     * carried over, since that is usually what was searched.
     */
    public function startAddingCustomer(): void
    {
        if (! auth()->user()->can(Permission::ManageCustomers->value)) {
            return;
        }

        $this->addingCustomer = true;
        $digits = Numbers::phoneDigits($this->customerSearch);
        $this->newPhone = strlen($digits) >= 9 ? $digits : '';
        $this->newName = $this->newPhone === '' ? trim($this->customerSearch) : '';
    }

    public function save(FlourService $flour, CustomerService $customers): void
    {
        $this->flourKg = Numbers::normalizeDigits(trim($this->flourKg));
        $this->bagsCount = Numbers::normalizeDigits(trim($this->bagsCount));
        $mode = FlourPricingMode::tryFrom($this->pricingMode) ?? FlourPricingMode::PerKilogram;

        if ($this->customerId === null && ! $this->addingCustomer) {
            throw ValidationException::withMessages(['customer' => 'اختر الزبون، أو أضفه إن لم يكن مسجلاً.']);
        }

        try {
            $deposit = DB::transaction(function () use ($flour, $customers, $mode) {
                $customer = $this->customerId !== null
                    ? Customer::query()->findOrFail($this->customerId)
                    : $this->newCustomer($customers);

                return $flour->receive(
                    auth()->user(),
                    $customer,
                    $this->flourKg,
                    $mode,
                    $mode === FlourPricingMode::PerBag && ctype_digit($this->bagsCount) ? (int) $this->bagsCount : null,
                );
            });
        } catch (ValidationException $exception) {
            $fields = ['flour_kg' => 'flourKg', 'bags_count' => 'bagsCount', 'name' => 'newName', 'phone' => 'newPhone'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $this->toastAfterRedirect("استُلم الطحين: إيصال {$deposit->receipt_number}. بانتظار الفحص.");
        $this->redirectRoute('flour.show', $deposit, navigate: true);
    }

    public function render(FlourService $flour): View
    {
        $mode = FlourPricingMode::tryFrom($this->pricingMode) ?? FlourPricingMode::PerKilogram;
        $kg = Numbers::normalizeDigits(trim($this->flourKg));
        $bags = Numbers::normalizeDigits(trim($this->bagsCount));

        return view('livewire.flour.receive', [
            'customer' => $this->customerId !== null ? Customer::query()->find($this->customerId) : null,
            'matches' => $this->matches(),
            'canAddCustomer' => auth()->user()->can(Permission::ManageCustomers->value),
            // By the bag but heavier than its full bags: charge by the kilo instead.
            'exceedsBags' => $mode === FlourPricingMode::PerBag
                && preg_match('/^\d{1,4}(\.\d{1,3})?$/', $kg) === 1
                && ctype_digit($bags)
                && $flour->exceedsBags($kg, (int) $bags),
            'modes' => FlourPricingMode::cases(),
        ]);
    }

    /**
     * @return Collection<int, Customer>
     */
    private function matches(): Collection
    {
        if ($this->customerId !== null || mb_strlen(trim($this->customerSearch)) < 2) {
            return collect();
        }

        return Customer::query()->active()->search($this->customerSearch)->orderBy('name')->limit(6)->get();
    }

    private function newCustomer(CustomerService $customers): Customer
    {
        if (! auth()->user()->can(Permission::ManageCustomers->value)) {
            throw ValidationException::withMessages(['customer' => 'لا تملك صلاحية إضافة عملاء. اختر عميلاً مسجلاً.']);
        }

        return $customers->save(auth()->user(), null, [
            'type' => CustomerType::Individual->value,
            'name' => $this->newName,
            'phone' => $this->newPhone,
        ]);
    }
}
