<?php

namespace App\Livewire\Purchases;

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The bakery's purchases, newest first, with what is still owed on them.
 * Search finds one by the bakery's number or the number on the supplier's
 * paper. Filters live in the address bar: read as untrusted input.
 */
#[Title('المشتريات')]
class Index extends Component
{
    use WithPagination;

    public const int PER_PAGE = 20;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'supplier', except: '')]
    public string $supplier = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    /** "daily": only the cashiers' daily purchases, to look them over. */
    #[Url(as: 'kind', except: '')]
    public string $kind = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePurchases->value);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $search = trim($this->search);
        $digits = Numbers::normalizeDigits($search);
        $status = InvoiceStatus::tryFrom($this->status);

        $query = Purchase::query()
            ->when(ctype_digit($this->supplier), fn ($query) => $query->where('supplier_id', (int) $this->supplier))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($this->kind === 'daily', fn ($query) => $query->where('is_daily', true))
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($digits, $search): void {
                if (ctype_digit($digits) && strlen($digits) <= 9) {
                    $query->where('number', (int) $digits);
                }

                $query->orWhere('supplier_reference', PurchaseService::normalizeReference($search));
            }));

        return view('livewire.purchases.index', [
            'purchases' => (clone $query)->with(['supplier', 'recordedBy'])->latest('purchased_on')->latest('id')->paginate(self::PER_PAGE),
            'totals' => (clone $query)->where('status', '!=', InvoiceStatus::Cancelled)
                ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(total - paid), 0) AS due')
                ->toBase()
                ->first(),
            'suppliers' => Supplier::query()->orderByDesc('is_active')->orderBy('name')->get(),
            'statuses' => InvoiceStatus::cases(),
            'filtering' => $search !== '' || $this->supplier !== '' || $this->status !== '' || $this->kind !== '',
        ]);
    }
}
