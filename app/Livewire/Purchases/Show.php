<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Models\Purchase;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One purchase in full: the supplier and the paper's number, each line
 * with its price per unit, and what was paid and is still owed. Payments
 * (4.6) and cancelling (4.8) will be added here.
 */
class Show extends Component
{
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

    public function render(): View
    {
        $purchase = Purchase::query()
            ->with(['supplier', 'recordedBy', 'cancelledBy', 'items' => fn ($query) => $query->with('material')->orderBy('id')])
            ->findOrFail($this->purchaseId);

        return view('livewire.purchases.show', ['purchase' => $purchase])->title("مشتريات {$purchase->number}");
    }
}
