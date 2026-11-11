<?php

namespace App\Livewire\Invoices;

use App\Models\Invoice;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One invoice in full: its lines, amounts, payments, prints and, if it was
 * cancelled, by whom and why. Read only: an issued invoice never changes.
 */
class Show extends Component
{
    #[Locked]
    public int $invoiceId;

    public function mount(Invoice $invoice): void
    {
        $this->invoiceId = $invoice->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->invoice());
    }

    public function render(): View
    {
        $invoice = $this->invoice()->load([
            'items', 'issuedBy', 'cancelledBy', 'customer', 'shift',
            'payments' => fn ($query) => $query->with(['transferMethod', 'receivedBy'])->orderBy('id'),
        ]);

        return view('livewire.invoices.show', [
            'invoice' => $invoice,
        ])->title("فاتورة {$invoice->number}");
    }

    private function invoice(): Invoice
    {
        return Invoice::query()->findOrFail($this->invoiceId);
    }
}
