<?php

namespace App\Livewire\Suppliers;

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\PaysSuppliers;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierRefund;
use App\Services\SupplierPaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * A supplier's statement: every purchase and payment in order, with what
 * was owed after each, and what is owed now. Paying from here settles the
 * oldest bills first (see PaysSuppliers).
 */
class Show extends Component
{
    use PaysSuppliers, ShowsToasts, WithPagination;

    public const int PER_PAGE = 25;

    #[Locked]
    public int $supplierId;

    public function mount(Supplier $supplier): void
    {
        $this->supplierId = $supplier->id;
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
        $supplier = $this->paymentSupplier();
        $entries = $payments->statement($supplier)->paginate(self::PER_PAGE);

        // The rows behind this page's lines, in three queries (a cancellation's row is its purchase).
        $ids = collect($entries->items())->groupBy('kind')->map(fn ($rows) => $rows->pluck('id'));
        $purchases = Purchase::query()
            ->whereIn('id', $ids->get('purchase', collect())->merge($ids->get('cancellation', collect())))
            ->with('cancelledBy')
            ->get()
            ->keyBy('id');
        $supplierPayments = SupplierPayment::query()
            ->whereIn('id', $ids->get('payment', collect()))
            ->with(['shift.user', 'allocations.purchase'])
            ->get()
            ->keyBy('id');
        $refunds = SupplierRefund::query()->whereIn('id', $ids->get('refund', collect()))->with(['shift.user', 'purchase'])->get()->keyBy('id');

        $active = Purchase::query()->where('supplier_id', $supplier->id)->where('status', '!=', InvoiceStatus::Cancelled);
        $paid = bcadd((string) SupplierPayment::query()->where('supplier_id', $supplier->id)->sum('amount'), '0', 2);
        $refunded = bcadd((string) SupplierRefund::query()->where('supplier_id', $supplier->id)->sum('amount'), '0', 2);

        return view('livewire.suppliers.show', [
            'supplier' => $supplier,
            'entries' => $entries,
            'purchases' => $purchases,
            'supplierPayments' => $supplierPayments,
            'refunds' => $refunds,
            'bought' => bcadd((string) (clone $active)->sum('total'), '0', 2),
            // What we paid and kept paid: payments less what came back.
            'paidTotal' => bcsub($paid, $refunded, 2),
            ...$this->paymentViewData($payments),
        ])->title("كشف حساب {$supplier->name}");
    }

    protected function paymentSupplier(): Supplier
    {
        return Supplier::query()->findOrFail($this->supplierId);
    }
}
