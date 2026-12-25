<?php

namespace App\Livewire\Institutions;

use App\Enums\Permission;
use App\Models\Customer;
use App\Services\InstitutionStatementService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\WhatsAppService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * An institution's statement of account: where it stands now (owed,
 * overdue, credit, waiting), then a period of invoices, payments and
 * refunds with the balance after each, and a printable copy to hand over.
 */
class Statement extends Component
{
    /** Only the server sets it. */
    #[Locked]
    public int $customerId;

    /** The period, as dates (Y-m-d). From the address bar: read as untrusted. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(Customer $customer, InstitutionStatementService $statements): void
    {
        // The owner passes every policy check: an individual's statement is refused here.
        abort_unless($customer->isInstitution(), 404);

        $this->customerId = $customer->id;
        $this->settlePeriod($statements);
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewStatement', $this->institution());
    }

    public function updatedFrom(): void
    {
        $this->settlePeriod(app(InstitutionStatementService::class));
    }

    public function updatedTo(): void
    {
        $this->settlePeriod(app(InstitutionStatementService::class));
    }

    public function render(InstitutionStatementService $statements, OrderService $orders, PaymentService $payments, WhatsAppService $whatsApp): View
    {
        $institution = $this->institution();
        $period = $statements->period($this->from, $this->to);

        return view('livewire.institutions.statement', [
            'institution' => $institution,
            'debt' => $orders->institutionDebt($institution),
            'credit' => $payments->credit($institution),
            'waiting' => $statements->waiting($institution),
            'statement' => $statements->statement($institution, $period['from'], $period['to']),
            'period' => $period,
            'canPay' => Gate::allows(Permission::RecordPayments->value),
            'whatsAppLink' => $whatsApp->balanceLink($institution),
            'phoneUsable' => $whatsApp->number($institution->phone) !== null,
        ])->title("كشف حساب {$institution->name}");
    }

    private function institution(): Customer
    {
        return Customer::query()->findOrFail($this->customerId);
    }

    /** Whatever was typed, show the period actually used. */
    private function settlePeriod(InstitutionStatementService $statements): void
    {
        $period = $statements->period($this->from, $this->to);
        $this->from = $period['from']->format('Y-m-d');
        $this->to = $period['to']->format('Y-m-d');
    }
}
