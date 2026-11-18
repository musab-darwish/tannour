<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * An institution paying what it owes, in one payment: cash at the counter
 * or a transfer. The money goes to the oldest invoices first, or to one
 * chosen invoice first and then the oldest; what is left over is its
 * credit. The spreading is worked out here, never taken from the screen.
 *
 * An archived institution still pays its debts, so it is not refused.
 *
 * Lock order: the institution first (as applyCredit() and delivery), so
 * nothing else changes its credit or debts meanwhile; then its payments
 * and invoices (applyCredit()), then the invoices this payment settles.
 */
class InstitutionPaymentService
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * The institution's invoices still owing, oldest first, with what each
     * still owes (pending transfers counted, so the same debt is not paid
     * twice while one awaits confirmation).
     *
     * @return EloquentCollection<int, Invoice> each with an `open` attribute
     */
    public function openInvoices(Customer $institution): EloquentCollection
    {
        return Invoice::query()
            ->where('customer_id', $institution->id)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->orderBy('issued_at')
            ->orderBy('id')
            ->get()
            ->each(fn (Invoice $invoice) => $invoice->setAttribute('open', $this->payments->openAmount($invoice)))
            ->filter(fn (Invoice $invoice): bool => bccomp((string) $invoice->getAttribute('open'), '0', 2) > 0)
            ->values();
    }

    /**
     * How an amount would be spread: the chosen invoice first (if any),
     * then the oldest, and the rest credit. For the review, and worked out
     * again when recording.
     *
     * @return array{amount: string, allocations: array<int, string>, credit: string, invoices: EloquentCollection<int, Invoice>}
     */
    public function plan(Customer $institution, string $amount, ?int $firstInvoiceId = null): array
    {
        $this->ensureInstitution($institution);

        $amount = Numbers::normalizeDigits(trim($amount));
        $this->payments->ensureValidAmount($amount);

        $invoices = $this->openInvoices($institution);

        if ($firstInvoiceId !== null && ! $invoices->contains('id', $firstInvoiceId)) {
            throw ValidationException::withMessages(['invoice' => 'هذه الفاتورة ليست من فواتير المؤسسة المفتوحة.']);
        }

        $order = $invoices->sortBy(fn (Invoice $invoice): int => $invoice->id === $firstInvoiceId ? 0 : 1, SORT_REGULAR)->values();
        $left = $amount;
        $allocations = [];

        foreach ($order as $invoice) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }

            $open = (string) $invoice->getAttribute('open');
            $share = bccomp($left, $open, 2) < 0 ? $left : $open;
            $allocations[$invoice->id] = $share;
            $left = bcsub($left, $share, 2);
        }

        return ['amount' => $amount, 'allocations' => $allocations, 'credit' => $left, 'invoices' => $invoices];
    }

    /**
     * Record the payment. A transfer waits for confirmation unless whoever
     * records it may confirm transfers. The same request twice records it
     * once.
     */
    public function receive(
        User $by,
        Customer $institution,
        string $amount,
        PaymentMethod $method,
        ?TransferMethod $transferMethod,
        ?string $reference,
        ?int $firstInvoiceId,
        string $requestToken,
    ): Payment {
        Gate::forUser($by)->authorize(Permission::RecordPayments->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Payment::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->samePayment($done, $institution, $by);
        }

        $this->ensureInstitution($institution);

        try {
            return DB::transaction(function () use ($by, $institution, $amount, $method, $transferMethod, $reference, $firstInvoiceId, $requestToken): Payment {
                Customer::query()->lockForUpdate()->findOrFail($institution->id);

                // The same payment sent twice at once waited here for the first.
                $paidMeanwhile = Payment::query()->where('request_token', $requestToken)->first();

                if ($paidMeanwhile !== null) {
                    return $this->samePayment($paidMeanwhile, $institution, $by);
                }

                // Its own credit first: money the bakery already holds for it.
                $this->payments->applyCredit($institution, $by);

                $plan = $this->plan($institution, $amount, $firstInvoiceId);

                return $this->payments->receive(
                    receiver: $by,
                    amount: $plan['amount'],
                    method: $method,
                    allocations: $plan['allocations'],
                    transferMethod: $transferMethod,
                    reference: $reference,
                    customer: $institution,
                    confirmed: $method === PaymentMethod::Cash || Gate::forUser($by)->allows(Permission::ConfirmTransfers->value),
                    requestToken: $requestToken,
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Payment::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->samePayment($done, $institution, $by) : throw $exception;
        }
    }

    private function ensureInstitution(Customer $customer): void
    {
        if (! $customer->isInstitution()) {
            throw ValidationException::withMessages(['customer' => 'هذه الشاشة لدفعات المؤسسات.']);
        }
    }

    /** A token belongs to whoever sent it, for that institution. */
    private function samePayment(Payment $done, Customer $institution, User $by): Payment
    {
        if ($done->customer_id !== $institution->id || $done->received_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
