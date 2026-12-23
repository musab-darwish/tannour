<?php

namespace App\Livewire\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Invoices, newest first. A cashier sees their own; whoever sees the
 * reports sees everyone's, and can filter by cashier.
 *
 * Search finds an invoice by its number or by a transfer number, however
 * that was typed. Filters live in the address bar, so everything read from
 * it is treated as untrusted input.
 */
#[Title('الفواتير')]
class Index extends Component
{
    use WithPagination;

    public const int PER_PAGE = 20;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'day', except: '')]
    public string $day = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'type', except: '')]
    public string $type = '';

    #[Url(as: 'cashier', except: '')]
    public string $cashier = '';

    #[Url(as: 'shift', except: '')]
    public string $shift = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', Invoice::class);
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function clearShift(): void
    {
        $this->shift = '';
        $this->resetPage();
    }

    public function render(): View
    {
        $viewAll = Gate::allows('viewAll', Invoice::class);
        $query = $this->filtered($viewAll);

        return view('livewire.invoices.index', [
            'invoices' => (clone $query)->with(['issuedBy', 'customer', 'payments.transferMethod'])->latest('id')->paginate(self::PER_PAGE),
            'totals' => (clone $query)->where('status', '!=', InvoiceStatus::Cancelled)
                ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->toBase()->first(),
            'viewAll' => $viewAll,
            'cashiers' => $viewAll ? User::query()->whereIn('id', Invoice::query()->select('issued_by'))->orderBy('name')->get(['id', 'name']) : collect(),
            'statuses' => InvoiceStatus::cases(),
            'types' => InvoiceType::cases(),
            'filtering' => $this->isFiltering(),
        ]);
    }

    /**
     * The query the filters describe. A search by number or transfer looks
     * at every date: the invoice may be from last week.
     *
     * @return Builder<Invoice>
     */
    private function filtered(bool $viewAll): Builder
    {
        $search = trim($this->search);
        $day = $this->validDay();
        $status = InvoiceStatus::tryFrom($this->status);
        $type = InvoiceType::tryFrom($this->type);
        $cashier = $viewAll && ctype_digit($this->cashier) ? (int) $this->cashier : null;
        $shift = ctype_digit($this->shift) ? (int) $this->shift : null;

        return Invoice::query()
            ->when(! $viewAll, fn ($query) => $query->where('issued_by', auth()->id()))
            ->when($search !== '', fn ($query) => $this->matching($query, $search))
            ->when($search === '' && $day !== null, fn ($query) => $query->where('issued_at', '>=', WorkDay::start($day))->where('issued_at', '<', WorkDay::end($day)))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($cashier, fn ($query) => $query->where('issued_by', $cashier))
            ->when($shift, fn ($query) => $query->where('shift_id', $shift));
    }

    /**
     * By invoice number (digits only) or by transfer number in any way of
     * writing it ("tx-5001" finds TX5001).
     *
     * @param  Builder<Invoice>  $query
     */
    private function matching(Builder $query, string $search): void
    {
        $reference = PaymentService::normalizeReference($search);

        // Nothing searchable typed (only spaces or dashes): nothing matches.
        if ($reference === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($query) use ($reference): void {
            $query->whereHas('payments', fn ($payments) => $payments->where('reference', $reference));

            if (ctype_digit($reference) && strlen($reference) <= 18) {
                $query->orWhere('number', (int) $reference);
            }
        });
    }

    private function validDay(): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->day) !== 1) {
            return null;
        }

        $day = Carbon::createFromFormat('!Y-m-d', $this->day);

        return $day !== null && $day->format('Y-m-d') === $this->day ? $day : null;
    }

    private function isFiltering(): bool
    {
        return trim($this->search) !== '' || $this->validDay() !== null || InvoiceStatus::tryFrom($this->status) !== null
            || InvoiceType::tryFrom($this->type) !== null || ctype_digit($this->cashier) || ctype_digit($this->shift);
    }
}
