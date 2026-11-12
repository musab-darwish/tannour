<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Livewire\Concerns\PaysSuppliers;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\SupplierPaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One purchase in full: the supplier and the paper's number, each line
 * with its price per unit, the payments made on it and what is still
 * owed. Paying it happens here too (see PaysSuppliers). Cancelling comes
 * in 4.8.
 */
class Show extends Component
{
    use PaysSuppliers, ShowsToasts;

    #[Locked]
    public int $purchaseId;

    public function mount(Purchase $purchase): void
    {
        $this->purchaseId = $purchase->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize(Permission::ManagePurchases->value);
    }

    public function render(SupplierPaymentService $payments): View
    {
        $purchase = Purchase::query()
            ->with([
                'supplier', 'recordedBy', 'cancelledBy',
                'items' => fn ($query) => $query->with('material')->orderBy('id'),
                'paymentAllocations' => fn ($query) => $query->with(['payment.recordedBy', 'payment.shift.user'])->orderBy('id'),
            ])
            ->findOrFail($this->purchaseId);

        return view('livewire.purchases.show', [
            'purchase' => $purchase,
            ...$this->paymentViewData($payments),
        ])->title("مشتريات {$purchase->number}");
    }

    protected function paymentSupplier(): Supplier
    {
        return $this->paymentPurchase()->supplier;
    }

    protected function paymentPurchase(): Purchase
    {
        return Purchase::query()->with('supplier')->findOrFail($this->purchaseId);
    }
}
