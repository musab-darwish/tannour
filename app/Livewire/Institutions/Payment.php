<?php

namespace App\Livewire\Institutions;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\TransferMethod;
use App\Services\InstitutionPaymentService;
use App\Services\PaymentService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * An institution paying what it owes: its open invoices oldest first, what
 * each still owes, its credit; then the amount and how it was paid, and a
 * review of how it will be spread before it is recorded. Opened from an
 * institution's invoice (that invoice first) or from the customers list.
 */
class Payment extends Component
{
    use ShowsToasts;

    /** Only the server sets it. */
    #[Locked]
    public int $customerId;

    /** One per page load: a double tap records the payment once. */
    #[Locked]
    public string $requestToken = '';

    /** Checked, and showing how it will be spread. */
    #[Locked]
    public bool $reviewing = false;

    /** The invoice to pay first, or "" for the oldest first. From the address bar: read as untrusted. */
    #[Url(as: 'invoice')]
    public string $firstInvoice = '';

    /** Shekels as typed, kept as text: never through a float. */
    public string $amount = '';

    /** cash or transfer. */
    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. The service checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::RecordPayments->value);
    }

    public function mount(Customer $customer, InstitutionPaymentService $institutionPayments): void
    {
        abort_unless($customer->isInstitution(), 404);

        $this->customerId = $customer->id;
        $this->requestToken = (string) Str::uuid();

        // Opened from an invoice: that invoice first, and what it still owes as the amount.
        $first = $institutionPayments->openInvoices($customer)->firstWhere('id', ctype_digit($this->firstInvoice) ? (int) $this->firstInvoice : null);
        $this->firstInvoice = $first !== null ? (string) $first->id : '';
        $this->amount = $first !== null ? (string) $first->getAttribute('open') : '';
    }

    /** Check the form, then show how the money will be spread. */
    public function review(InstitutionPaymentService $institutionPayments, PaymentService $payments): void
    {
        $this->resetValidation();

        $this->asFields(function () use ($institutionPayments, $payments): void {
            $institutionPayments->plan($this->institution(), $this->amount, $this->firstInvoiceId());
            $payments->checkMethod($this->method, $this->transferMethod(), $this->reference);
        });

        $this->amount = Numbers::normalizeDigits(trim($this->amount));
        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    public function record(InstitutionPaymentService $institutionPayments, PaymentService $payments): void
    {
        if (! $this->reviewing) {
            return;
        }

        try {
            $this->asFields(function () use ($institutionPayments, $payments): void {
                $method = $payments->checkMethod($this->method, $this->transferMethod(), $this->reference);
                $institution = $this->institution();

                $transfer = $method === PaymentMethod::Transfer;

                $payment = $institutionPayments->receive(
                    auth()->user(),
                    $institution,
                    $this->amount,
                    $method,
                    $transfer ? $this->transferMethod() : null,
                    $transfer ? $this->reference : null,
                    $this->firstInvoiceId(),
                    $this->requestToken,
                );

                $this->toastAfterRedirect('سُجّلت دفعة '.Money::display($payment->amount)." من {$institution->name}"
                    .($payment->status === PaymentStatus::Pending ? '، بانتظار تأكيد وصول الحوالة.' : '.'));
            });
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        // Back to where it shows: the invoice it was opened from, or the institution's statement
        // (whoever records payments may read it).
        $this->firstInvoiceId() !== null
            ? $this->redirectRoute('invoices.show', $this->firstInvoiceId(), navigate: true)
            : $this->redirectRoute('institutions.statement', $this->customerId, navigate: true);
    }

    /** Credit was refunded below: render again, so the figures above show it. */
    #[On('credit-refunded')]
    public function refreshCredit(): void {}

    public function render(InstitutionPaymentService $institutionPayments, PaymentService $payments): View
    {
        $institution = $this->institution();

        return view('livewire.institutions.payment', [
            'institution' => $institution,
            'invoices' => $institutionPayments->openInvoices($institution),
            'credit' => $payments->credit($institution),
            'plan' => $this->reviewing ? $this->planOrNull($institutionPayments) : null,
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
            'chosenTransferMethod' => $this->reviewing ? $this->transferMethod() : null,
            'confirmsTransfers' => Gate::allows(Permission::ConfirmTransfers->value),
        ])->title("دفعة من {$institution->name}");
    }

    private function institution(): Customer
    {
        return Customer::query()->findOrFail($this->customerId);
    }

    private function firstInvoiceId(): ?int
    {
        return ctype_digit($this->firstInvoice) ? (int) $this->firstInvoice : null;
    }

    private function transferMethod(): ?TransferMethod
    {
        return ctype_digit($this->transferMethodId) ? TransferMethod::query()->active()->find((int) $this->transferMethodId) : null;
    }

    /**
     * @return array{amount: string, allocations: array<int, string>, credit: string, invoices: EloquentCollection<int, Invoice>}|null
     */
    private function planOrNull(InstitutionPaymentService $institutionPayments): ?array
    {
        try {
            return $institutionPayments->plan($this->institution(), $this->amount, $this->firstInvoiceId());
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Run a check or the service, and put any refusal under the field it is about.
     *
     * @param  callable(): void  $action
     */
    private function asFields(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $fields = ['transfer_method' => 'transferMethodId', 'reference' => 'reference', 'method' => 'method', 'invoice' => 'firstInvoice'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'amount' => $messages])
                ->all());
        }
    }
}
