<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Models\CreditRefund;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Receiving money and settling invoices with it.
 *
 * Every rule is checked here, inside one transaction with the affected
 * rows locked, and most of them again by the database (see the payments
 * and payment_allocations migrations):
 *  - cash only into the receiver's open shift;
 *  - a transfer needs an active transfer method and a reference that was
 *    never used in that method (even if its invoice was cancelled);
 *  - the whole amount is spread over the invoices, none beyond what it
 *    still owes, none cancelled.
 *
 * An invoice's `paid` counts confirmed payments only: a pending transfer
 * settles nothing until someone confirms it arrived, and a rejected one
 * never does.
 */
class PaymentService
{
    public const string MAX_AMOUNT = '999999.99';

    public function __construct(private readonly ShiftService $shifts) {}

    /**
     * A transfer number as people type it ("tx-123 45", "١٢٣٤٥") to the form
     * it is stored and compared in ("TX12345"): Western digits, upper case,
     * no spaces or dashes. Two ways of writing the same transfer are then
     * one reference, and cannot both be used.
     */
    public static function normalizeReference(string $reference): string
    {
        return strtoupper((string) preg_replace('/[\s\-_.\/]+/u', '', Numbers::normalizeDigits($reference)));
    }

    /**
     * The payment that already used this reference in this transfer method,
     * if any. For a friendly message before saving; the unique index is
     * what actually guarantees it.
     */
    public function paymentWithReference(TransferMethod $method, string $reference): ?Payment
    {
        return Payment::query()
            ->with('invoices')
            ->where('transfer_method_id', $method->id)
            ->where('reference', self::normalizeReference($reference))
            ->first();
    }

    /**
     * Record money received and spread it over invoices.
     *
     * An institution may pay more than its invoices take, or ahead of any
     * invoice: what is not spread stays its credit (see credit()). Anyone
     * else's payment is spread whole. A customer's payment settles only
     * that customer's invoices.
     *
     * @param  array<int, string>  $allocations  invoice id => amount; together exactly $amount, or up to it for an institution
     * @param  bool  $confirmed  false for a transfer nobody has checked yet
     * @param  bool  $logged  false when the caller logs the whole operation itself (a sale is one entry, not two)
     * @param  ?Order  $order  the institution's order it was paid for, ahead of delivery
     * @param  ?string  $requestToken  for a payment recorded on its own; the caller checks it first and holds the transaction
     * @param  ?CarbonInterface  $receivedAt  when the money was taken, if before now: a sale entered from the paper book
     */
    public function receive(
        User $receiver,
        string $amount,
        PaymentMethod $method,
        array $allocations,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
        ?Customer $customer = null,
        bool $confirmed = true,
        bool $logged = true,
        ?Order $order = null,
        ?string $requestToken = null,
        ?CarbonInterface $receivedAt = null,
    ): Payment {
        // Money is taken by whoever sells, takes flour in, or records payments; its callers check their own step too.
        if (Gate::forUser($receiver)->none([Permission::CreateSales->value, Permission::ManageFlourDeposits->value, Permission::RecordPayments->value])) {
            throw new AuthorizationException('لا تملك صلاحية استلام الدفعات.');
        }

        $this->ensureValidAmount($amount);
        $this->ensureAllocationsAddUp($amount, $allocations, $customer?->isInstitution() === true);

        if ($order !== null && ($customer === null || $order->customer_id !== $customer->id)) {
            throw ValidationException::withMessages(['order' => 'الطلب ليس لهذه المؤسسة.']);
        }

        if ($order?->status === OrderStatus::Cancelled) {
            throw ValidationException::withMessages(['order' => "الطلب #{$order->id} ملغى."]);
        }

        $reference = $reference !== null ? self::normalizeReference($reference) : null;

        if ($method === PaymentMethod::Transfer) {
            $this->ensureValidTransfer($transferMethod, $reference);
        } elseif ($transferMethod !== null || $reference !== null) {
            throw ValidationException::withMessages(['method' => 'الدفع النقدي بلا تطبيق تحويل ولا رقم حوالة.']);
        }

        if ($method === PaymentMethod::Cash && ! $confirmed) {
            throw ValidationException::withMessages(['method' => 'النقد يُستلم باليد، فهو مؤكد دائماً.']);
        }

        try {
            return DB::transaction(function () use ($receiver, $amount, $method, $allocations, $transferMethod, $reference, $customer, $confirmed, $logged, $order, $requestToken, $receivedAt): Payment {
                $shift = $this->receiverShift($receiver, $method, $receivedAt);
                $invoices = $this->lockedInvoices(array_keys($allocations));

                foreach ($allocations as $invoiceId => $share) {
                    if ($customer !== null && $invoices[$invoiceId]->customer_id !== $customer->id) {
                        throw ValidationException::withMessages(['allocations' => "الفاتورة {$invoices[$invoiceId]->number} ليست لـ{$customer->name}."]);
                    }

                    $this->ensureInvoiceCanTake($invoices[$invoiceId], $share);
                }

                $payment = Payment::create([
                    'kind' => PaymentKind::Payment,
                    'method' => $method,
                    'amount' => $amount,
                    'customer_id' => $customer?->id,
                    'order_id' => $order?->id,
                    'shift_id' => $shift?->id,
                    'transfer_method_id' => $transferMethod?->id,
                    'reference' => $reference,
                    'request_token' => $requestToken,
                    'status' => $confirmed ? PaymentStatus::Confirmed : PaymentStatus::Pending,
                    // A sale from the paper book was paid when it was made, not when entered.
                    'received_at' => $receivedAt ?? now(),
                    'received_by' => $receiver->id,
                    'confirmed_at' => $confirmed ? now() : null,
                    'confirmed_by' => $confirmed ? $receiver->id : null,
                ]);

                foreach ($allocations as $invoiceId => $share) {
                    PaymentAllocation::create(['payment_id' => $payment->id, 'invoice_id' => $invoiceId, 'amount' => $share]);
                }

                $invoices->each(fn (Invoice $invoice) => $this->refreshPaid($invoice));

                if (! $logged) {
                    return $payment;
                }

                ActivityLog::record(ActivityDescription::PaymentReceived, $payment, [
                    'attributes' => [
                        'amount' => $payment->amount,
                        'method' => $payment->method->value,
                        'transfer_method' => $transferMethod?->name,
                        'reference' => $reference,
                        'invoices' => $invoices->pluck('number')->map(fn (int $number): string => (string) $number)->values()->all(),
                        'order' => $order !== null ? "#{$order->id}" : null,
                        'credit' => bccomp($credit = bcsub($amount, $this->sumOf($allocations), 2), '0', 2) > 0 ? $credit : null,
                    ],
                ], causer: $receiver);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same request twice: its caller answers with the first.
            if ($requestToken !== null && Payment::query()->where('request_token', $requestToken)->exists()) {
                throw $exception;
            }

            // Two requests with the same reference at the same moment: the
            // index let the first through, and the second ends up here.
            $this->ensureReferenceIsFree($transferMethod, (string) $reference);

            throw ValidationException::withMessages(['reference' => 'رقم الحوالة مستخدم.']);
        }
    }

    /**
     * An institution's credit: what its payments brought in beyond the
     * invoices they settle, to be taken off what it owes. Only money
     * known to have arrived is credit; what pending transfers would add is
     * shown apart, and a rejected transfer adds nothing.
     *
     * - available: all of it, confirmed;
     * - reserved: the part paid ahead for orders still to be delivered,
     *   taken only off those orders' invoices;
     * - free: the rest, taken off any invoice, or refunded;
     * - pending: what pending transfers would add once confirmed.
     *
     * @return array{available: string, reserved: string, free: string, pending: string}
     */
    public function credit(Customer $customer): array
    {
        $total = fn (iterable $credits): string => collect($credits)->reduce(fn (string $sum, array $credit): string => bcadd($sum, $credit['left'], 2), '0.00');

        $confirmed = $this->creditsOf($customer, PaymentStatus::Confirmed);
        $reserved = $total($confirmed->filter(fn (array $credit): bool => $credit['reserved']));
        $available = $total($confirmed);

        return [
            'available' => $available,
            'reserved' => $reserved,
            'free' => bcsub($available, $reserved, 2),
            'pending' => $total($this->creditsOf($customer, PaymentStatus::Pending)),
        ];
    }

    /**
     * Of an institution's credit, what is kept for this order while it is
     * still to be delivered: confirmed money paid ahead for it, less what
     * left it since. On the order's screen it is not another order's.
     */
    public function reservedFor(Order $order): string
    {
        return $this->creditsOf($order->customer, PaymentStatus::Confirmed)
            ->filter(fn (array $credit): bool => $credit['reserved'] && $credit['payment']->order_id === $order->id)
            ->reduce(fn (string $sum, array $credit): string => bcadd($sum, $credit['left'], 2), '0.00');
    }

    /**
     * Each of the institution's payments with money left on it: its amount,
     * less what still holds money on invoices, less what was refunded from
     * it. Oldest first. Reserved while it was paid ahead for an order still
     * to be delivered.
     *
     * @return Collection<int, array{payment: Payment, left: string, reserved: bool}>
     */
    private function creditsOf(Customer $customer, PaymentStatus $status, bool $lock = false): Collection
    {
        return Payment::query()
            ->where('customer_id', $customer->id)
            ->where('kind', PaymentKind::Payment)
            ->where('status', $status)
            ->with('order')
            ->withSum(['allocations as holding_sum' => fn (Builder $allocations) => self::holdingMoney($allocations)], 'amount')
            ->withSum('creditRefunds as refunded_sum', 'amount')
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get()
            ->map(fn (Payment $payment): array => [
                'payment' => $payment,
                'left' => bcsub(
                    $payment->amount,
                    bcadd(bcadd((string) ($payment->getAttribute('holding_sum') ?? '0'), '0', 2), bcadd((string) ($payment->getAttribute('refunded_sum') ?? '0'), '0', 2), 2),
                    2,
                ),
                'reserved' => $payment->order !== null && $payment->order->status->isOpen(),
            ])
            ->filter(fn (array $credit): bool => bccomp($credit['left'], '0', 2) > 0)
            ->values();
    }

    /**
     * Take an institution's credit off what it owes, and return what was
     * applied. Run whenever credit or debt appears: an invoice issued on
     * delivery, a payment recorded, a transfer confirmed or rejected, an
     * order paid ahead cancelled, an invoice's money given back as credit. So credit
     * that is free never sits beside an unpaid invoice: the institution is
     * never reminded of a debt it has already paid, nor given back money
     * while it owes.
     *
     * - Only confirmed money is applied.
     * - A payment made ahead for an order waits for that order: while the
     *   order is open it is kept for it, once delivered it goes to that
     *   order's invoice first, and if the order was cancelled it is plain
     *   credit.
     * - Plain credit goes to the oldest unpaid invoices first.
     *
     * Part of a larger operation: the caller holds the transaction. The
     * customer's row is locked first, so two operations on the same
     * institution's credit run one after the other; then its payments,
     * then its invoices (payment before invoice, as everywhere).
     *
     * @return list<array{invoice: int, amount: string}>
     */
    public function applyCredit(Customer $customer, User $by): array
    {
        if (Gate::forUser($by)->none([Permission::ManageInstitutionInvoices->value, Permission::ConfirmTransfers->value, Permission::RecordPayments->value, Permission::CancelInvoices->value])) {
            throw new AuthorizationException('لا تملك صلاحية تخصيص الرصيد الدائن.');
        }

        if (! $customer->isInstitution()) {
            return [];
        }

        Customer::query()->lockForUpdate()->findOrFail($customer->id);

        // Credit left, and not kept for an order still to be delivered.
        $credits = $this->creditsOf($customer, PaymentStatus::Confirmed, lock: true)
            ->reject(fn (array $credit): bool => $credit['reserved']);

        if ($credits->isEmpty()) {
            return [];
        }

        $invoices = Invoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $open = $invoices->mapWithKeys(fn (Invoice $invoice): array => [$invoice->id => $this->openAmount($invoice)]);
        $applied = [];

        foreach ($credits as ['payment' => $payment, 'left' => $left]) {
            // Its own order's invoice first, then the oldest.
            $targets = $invoices->sortBy(fn (Invoice $invoice): array => [$invoice->id === $payment->order?->invoice_id ? 0 : 1, $invoice->issued_at->getTimestamp(), $invoice->id]);

            foreach ($targets as $invoice) {
                $share = bccomp($left, $open[$invoice->id], 2) < 0 ? $left : $open[$invoice->id];

                if (bccomp($share, '0', 2) <= 0) {
                    continue;
                }

                PaymentAllocation::create(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount' => $share]);
                $open[$invoice->id] = bcsub($open[$invoice->id], $share, 2);
                $left = bcsub($left, $share, 2);
                $applied[] = ['invoice' => $invoice->id, 'amount' => $share];

                if (bccomp($left, '0', 2) === 0) {
                    break;
                }
            }
        }

        if ($applied === []) {
            return [];
        }

        $touched = $invoices->whereIn('id', array_unique(array_column($applied, 'invoice')));
        $touched->each(fn (Invoice $invoice) => $this->refreshPaid($invoice));

        ActivityLog::record(ActivityDescription::CreditApplied, $customer, [
            'attributes' => [
                'amount' => array_reduce($applied, fn (string $sum, array $part): string => bcadd($sum, $part['amount'], 2), '0.00'),
                'invoices' => $touched->pluck('number')->map(fn (int $number): string => (string) $number)->values()->all(),
            ],
        ], causer: $by);

        return $applied;
    }

    /**
     * Give an institution its credit back (one that stopped ordering): cash
     * out of an open shift's drawer, or a transfer. Only free credit: money
     * paid ahead for an order still to be delivered is the order's (cancel
     * the order first). The money is taken from its oldest payments first,
     * and recorded against them (credit_refunds), so it is never spread
     * over an invoice again. A sensitive permission; the reason is kept.
     *
     * Lock order: the institution, its payments, then the shift.
     */
    public function refundCredit(
        User $by,
        Customer $institution,
        string $amount,
        PaymentMethod $method,
        ?Shift $shift,
        ?TransferMethod $transferMethod,
        ?string $reference,
        string $reason,
        string $requestToken,
    ): Payment {
        Gate::forUser($by)->authorize(Permission::RefundCredit->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Payment::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameRefund($done, $institution, $by);
        }

        if (! $institution->isInstitution()) {
            throw ValidationException::withMessages(['amount' => 'يُرد الرصيد الدائن للمؤسسات فقط.']);
        }

        $amount = Numbers::normalizeDigits(trim($amount));
        $this->ensureValidAmount($amount);
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الرد (من 5 أحرف حتى 500).']);
        }

        $reference = $method === PaymentMethod::Transfer ? self::normalizeReference((string) $reference) : null;

        if ($method === PaymentMethod::Transfer) {
            $this->ensureValidTransfer($transferMethod, $reference);
        }

        try {
            return DB::transaction(function () use ($by, $institution, $amount, $method, $shift, $transferMethod, $reference, $reason, $requestToken): Payment {
                Customer::query()->lockForUpdate()->findOrFail($institution->id);

                // The same refund sent twice at once waited here for the first.
                $refundedMeanwhile = Payment::query()->where('request_token', $requestToken)->first();

                if ($refundedMeanwhile !== null) {
                    return $this->sameRefund($refundedMeanwhile, $institution, $by);
                }

                $free = $this->creditsOf($institution, PaymentStatus::Confirmed, lock: true)->reject(fn (array $credit): bool => $credit['reserved']);
                $freeTotal = $free->reduce(fn (string $sum, array $credit): string => bcadd($sum, $credit['left'], 2), '0.00');

                if (bccomp($amount, $freeTotal, 2) > 0) {
                    throw ValidationException::withMessages(['amount' => "الرصيد الحر لـ{$institution->name} ".Money::display($freeTotal).' فقط.']);
                }

                $refund = Payment::create([
                    'kind' => PaymentKind::Refund,
                    'method' => $method,
                    'amount' => $amount,
                    'customer_id' => $institution->id,
                    'shift_id' => $method === PaymentMethod::Cash ? $this->refundShift($shift, $amount)->id : null,
                    'transfer_method_id' => $method === PaymentMethod::Transfer ? $transferMethod?->id : null,
                    'reference' => $reference,
                    'note' => $reason,
                    'request_token' => $requestToken,
                    'status' => PaymentStatus::Confirmed,
                    'received_at' => now(),
                    'received_by' => $by->id,
                    'confirmed_at' => now(),
                    'confirmed_by' => $by->id,
                ]);

                // From the oldest payments first.
                $left = $amount;

                foreach ($free as ['payment' => $payment, 'left' => $available]) {
                    $share = bccomp($left, $available, 2) < 0 ? $left : $available;
                    CreditRefund::create(['refund_id' => $refund->id, 'payment_id' => $payment->id, 'amount' => $share]);
                    $left = bcsub($left, $share, 2);

                    if (bccomp($left, '0', 2) === 0) {
                        break;
                    }
                }

                ActivityLog::record(ActivityDescription::CreditRefunded, $institution, [
                    'attributes' => [
                        'amount' => $amount,
                        'method' => $method->value,
                        'transfer_method' => $transferMethod?->name,
                        'reference' => $reference,
                        'note' => $reason,
                    ],
                ], causer: $by);

                return $refund;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Payment::query()->where('request_token', $requestToken)->first();

            if ($done !== null) {
                return $this->sameRefund($done, $institution, $by);
            }

            $this->ensureReferenceIsFree($transferMethod, (string) $reference);

            throw $exception;
        }
    }

    /**
     * Confirm that a pending transfer arrived; only then does it count
     * toward the invoices it was spread over. For whoever may confirm
     * transfers (checked here).
     */
    public function confirm(Payment $payment, User $confirmer): Payment
    {
        Gate::forUser($confirmer)->authorize(Permission::ConfirmTransfers->value);

        return DB::transaction(function () use ($payment, $confirmer): Payment {
            // The customer before the payment, as applyCredit() and delivery lock them.
            $customer = $payment->customer_id !== null ? Customer::query()->lockForUpdate()->find($payment->customer_id) : null;
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            $this->ensurePending($payment);

            $invoices = $this->lockedInvoices($payment->allocations()->pluck('invoice_id')->all());

            $payment->update([
                'status' => PaymentStatus::Confirmed,
                'confirmed_at' => now(),
                'confirmed_by' => $confirmer->id,
            ]);

            $invoices->each(fn (Invoice $invoice) => $this->refreshPaid($invoice));

            ActivityLog::record(ActivityDescription::PaymentConfirmed, $payment, causer: $confirmer);

            // What it brought beyond its invoices is credit now: take it off what the institution owes.
            if ($customer !== null) {
                $this->applyCredit($customer, $confirmer);
            }

            return $payment;
        });
    }

    /**
     * A pending transfer that never arrived: a wrong number, or a transfer
     * that does not exist. It stays, with who rejected it and why, and its
     * number stays taken; it no longer holds anything of its invoices, so
     * they can be paid another way. Final: for a transfer known not to be
     * coming, not one that is only late. For whoever may confirm transfers.
     */
    public function reject(Payment $payment, User $rejecter, string $reason): Payment
    {
        Gate::forUser($rejecter)->authorize(Permission::ConfirmTransfers->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الرفض (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($payment, $rejecter, $reason): Payment {
            // The customer before the payment, as confirming, applyCredit() and delivery lock them.
            $customer = $payment->customer_id !== null ? Customer::query()->lockForUpdate()->find($payment->customer_id) : null;
            $payment = Payment::query()->with('transferMethod')->lockForUpdate()->findOrFail($payment->id);

            $this->ensurePending($payment);

            // Locked like confirming does, so a payment being spread over them waits for this.
            $invoices = $this->lockedInvoices($payment->allocations()->pluck('invoice_id')->all());

            $payment->update([
                'status' => PaymentStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => $rejecter->id,
                'rejected_reason' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::PaymentRejected, $payment, [
                'attributes' => [
                    'amount' => $payment->amount,
                    'transfer_method' => $payment->transferMethod?->name,
                    'reference' => $payment->reference,
                    'invoices' => $invoices->pluck('number')->map(fn (int $number): string => (string) $number)->values()->all(),
                    'note' => $reason,
                ],
            ], causer: $rejecter);

            // Its invoices are owed again: credit that could not go to them while the transfer held them goes now.
            if ($customer !== null) {
                $this->applyCredit($customer, $rejecter);
            }

            return $payment;
        });
    }

    /**
     * Give back what an invoice was paid, as a refund linked to it: cash out
     * of $shift's drawer (which lowers the cash it should hold), or a
     * transfer with its own reference. Used when an invoice is cancelled;
     * the caller holds the transaction, the invoice lock and the log entry.
     */
    public function refund(
        User $refunder,
        Invoice $invoice,
        string $amount,
        PaymentMethod $method,
        ?Shift $shift = null,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
    ): Payment {
        $this->ensureValidAmount($amount);

        if (bccomp($amount, $invoice->paid, 2) > 0) {
            throw ValidationException::withMessages(['amount' => 'لا يُرد أكثر مما دُفع في الفاتورة.']);
        }

        $reference = $reference !== null ? self::normalizeReference($reference) : null;

        if ($method === PaymentMethod::Transfer) {
            $this->ensureValidTransfer($transferMethod, $reference);
            $shift = null;
        } else {
            $transferMethod = null;
            $reference = null;
            $shift = $this->refundShift($shift, $amount);
        }

        try {
            return DB::transaction(function () use ($refunder, $invoice, $amount, $method, $shift, $transferMethod, $reference): Payment {
                $payment = Payment::create([
                    'kind' => PaymentKind::Refund,
                    'method' => $method,
                    'amount' => $amount,
                    'customer_id' => $invoice->customer_id,
                    'shift_id' => $shift?->id,
                    'transfer_method_id' => $transferMethod?->id,
                    'reference' => $reference,
                    'status' => PaymentStatus::Confirmed,
                    'received_at' => now(),
                    'received_by' => $refunder->id,
                    'confirmed_at' => now(),
                    'confirmed_by' => $refunder->id,
                ]);

                PaymentAllocation::create(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount' => $amount]);

                $this->refreshPaid($invoice);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            $this->ensureReferenceIsFree($transferMethod, (string) $reference);

            throw ValidationException::withMessages(['reference' => 'رقم الحوالة مستخدم.']);
        }
    }

    /**
     * The drawer cash is refunded from: an open shift of today, locked so
     * its closing waits for the refund, and holding at least the amount (by
     * its records): a refund never leaves a drawer owing cash it never had.
     */
    private function refundShift(?Shift $shift, string $amount): Shift
    {
        $shift = $shift !== null ? Shift::query()->with('user')->lockForUpdate()->find($shift->id) : null;

        if ($shift === null || ! $shift->isOpen()) {
            throw ValidationException::withMessages(['refund_shift' => 'يُرد النقد من درج وردية مفتوحة. اختر وردية، أو ردّ بالتحويل.']);
        }

        if ($shift->isLeftOver()) {
            throw ValidationException::withMessages(['refund_shift' => 'هذه الوردية مفتوحة منذ يوم سابق، ولا يُصرف من درجها قبل إغلاقها.']);
        }

        $inDrawer = $this->shifts->expectedCash($shift);

        if (bccomp($amount, $inDrawer, 2) > 0) {
            throw ValidationException::withMessages([
                'refund_shift' => "في درج وردية {$shift->user->name} ".Money::display($inDrawer).' فقط. ردّ بالتحويل، أو من درج وردية أخرى.',
            ]);
        }

        return $shift;
    }

    /**
     * Set what an invoice has been paid, from its confirmed payments minus
     * confirmed refunds, and its status with it. A cancelled invoice keeps
     * its status.
     */
    private function refreshPaid(Invoice $invoice): void
    {
        $paid = PaymentAllocation::query()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payment_allocations.invoice_id', $invoice->id)
            ->where('payments.status', PaymentStatus::Confirmed)
            ->selectRaw("COALESCE(SUM(CASE WHEN payments.kind = 'refund' THEN -payment_allocations.amount ELSE payment_allocations.amount END), 0) AS paid")
            ->value('paid');

        $paid = bcadd((string) $paid, '0', 2);

        $invoice->update([
            'paid' => $paid,
            'status' => $invoice->isCancelled() ? InvoiceStatus::Cancelled : InvoiceStatus::fromAmounts($paid, $invoice->total),
        ]);
    }

    /**
     * Cash goes into the receiver's open shift, and cannot come in without
     * one. A transfer is linked to the shift if there is one, so the shift's
     * report can list its transfers apart from its cash.
     *
     * New cash waits while that shift is left over from an earlier day,
     * until it is closed with a cash count. Cash taken earlier, written in
     * the paper book while the system was down (an outage past the start of
     * the working day leaves its shift over), is in that drawer already: it
     * goes in, so the count that closes the shift finds it recorded.
     */
    private function receiverShift(User $receiver, PaymentMethod $method, ?CarbonInterface $receivedAt): ?Shift
    {
        $shift = Shift::query()->open()->where('user_id', $receiver->id)->lockForUpdate()->first();

        if ($shift === null && $method === PaymentMethod::Cash) {
            throw ValidationException::withMessages(['method' => 'لا يُستلم نقد بلا وردية مفتوحة. افتح وردية أولاً.']);
        }

        if ($shift !== null && $shift->isLeftOver() && $method === PaymentMethod::Cash && $receivedAt === null) {
            throw ValidationException::withMessages(['method' => 'ورديتك مفتوحة منذ يوم سابق. أغلقها بعدّ النقد قبل استلام نقد جديد.']);
        }

        return $shift;
    }

    /**
     * The invoices, locked in id order (always the same order, so two
     * payments touching the same invoices cannot deadlock).
     *
     * @param  list<int>  $ids
     * @return Collection<int, Invoice> keyed by id
     */
    private function lockedInvoices(array $ids): Collection
    {
        $invoices = Invoice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        if ($invoices->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['allocations' => 'إحدى الفواتير غير موجودة.']);
        }

        return $invoices;
    }

    /** A refund's token belongs to whoever sent it, for that institution. */
    private function sameRefund(Payment $done, Customer $institution, User $by): Payment
    {
        if ($done->kind !== PaymentKind::Refund || $done->customer_id !== $institution->id || $done->received_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }

    /** Only a transfer still waiting is confirmed or rejected: either is final. */
    private function ensurePending(Payment $payment): void
    {
        if ($payment->status !== PaymentStatus::Pending) {
            throw ValidationException::withMessages([
                'payment' => $payment->status === PaymentStatus::Rejected ? 'هذه الحوالة مرفوضة من قبل.' : 'هذه الدفعة مؤكدة من قبل.',
            ]);
        }
    }

    /**
     * Narrow allocations to those still holding their money: on an invoice
     * that stands, or on a cancelled one whose money was given back by a
     * refund. A cancelled institution invoice whose money was not given back
     * returns it to the institution as credit (CancellationService), so its
     * allocations hold nothing any more.
     *
     * @param  Builder<PaymentAllocation>  $allocations
     */
    private static function holdingMoney(Builder $allocations): void
    {
        $allocations->whereHas('invoice', fn (Builder $invoice) => $invoice->where(
            fn (Builder $standing) => $standing
                ->where('status', '!=', InvoiceStatus::Cancelled)
                ->orWhereHas('payments', fn (Builder $payments) => $payments->where('kind', PaymentKind::Refund)),
        ));
    }

    /**
     * What an invoice still owes, counting pending payments too: the same
     * debt must not be claimed by two transfers while one awaits
     * confirmation. A rejected transfer claims nothing.
     */
    public function openAmount(Invoice $invoice): string
    {
        $claimed = PaymentAllocation::query()->where('invoice_id', $invoice->id)
            ->whereHas('payment', fn ($query) => $query->where('kind', PaymentKind::Payment)->where('status', '!=', PaymentStatus::Rejected))
            ->sum('amount');

        return bcsub($invoice->total, bcadd((string) $claimed, '0', 2), 2);
    }

    private function ensureInvoiceCanTake(Invoice $invoice, string $share): void
    {
        if ($invoice->isCancelled()) {
            throw ValidationException::withMessages(['allocations' => "الفاتورة {$invoice->number} ملغاة ولا تُدفع."]);
        }

        $open = $this->openAmount($invoice);

        if (bccomp($share, $open, 2) > 0) {
            throw ValidationException::withMessages([
                'allocations' => "الفاتورة {$invoice->number} عليها ".Money::display(bccomp($open, '0', 2) > 0 ? $open : '0.00').' فقط.',
            ]);
        }
    }

    /**
     * The whole amount spread over invoices; for an institution, up to it
     * (the rest is its credit), and possibly none of it yet.
     *
     * @param  array<int, string>  $allocations
     */
    private function ensureAllocationsAddUp(string $amount, array $allocations, bool $mayLeaveCredit): void
    {
        if ($allocations === [] && ! $mayLeaveCredit) {
            throw ValidationException::withMessages(['allocations' => 'الدفعة تُخصَّص لفاتورة واحدة على الأقل.']);
        }

        foreach ($allocations as $share) {
            $this->ensureValidAmount((string) $share, 'allocations');
        }

        $comparison = bccomp($this->sumOf($allocations), $amount, 2);

        if ($comparison > 0 || ($comparison < 0 && ! $mayLeaveCredit)) {
            throw ValidationException::withMessages([
                'allocations' => $mayLeaveCredit ? 'ما خُصّص للفواتير أكثر من مبلغ الدفعة.' : 'مجموع ما خُصّص للفواتير لا يساوي مبلغ الدفعة.',
            ]);
        }
    }

    /**
     * @param  array<int, string>  $allocations
     */
    private function sumOf(array $allocations): string
    {
        return array_reduce($allocations, fn (string $sum, string $share): string => bcadd($sum, $share, 2), '0.00');
    }

    /**
     * The way money is paid, as a screen sends it ("cash" or "transfer"),
     * checked before its review step: a transfer needs an active method and
     * a reference never used before. receive() checks it all again.
     */
    public function checkMethod(string $method, ?TransferMethod $transferMethod, ?string $reference): PaymentMethod
    {
        $chosen = PaymentMethod::tryFrom($method) ?? throw ValidationException::withMessages(['method' => 'اختر نقداً أو تحويلاً.']);

        if ($chosen === PaymentMethod::Transfer) {
            $this->ensureValidTransfer($transferMethod, self::normalizeReference((string) $reference));
        }

        return $chosen;
    }

    private function ensureValidTransfer(?TransferMethod $transferMethod, ?string $reference): void
    {
        if ($transferMethod === null || ! $transferMethod->is_active) {
            throw ValidationException::withMessages(['transfer_method' => 'اختر تطبيق تحويل فعّالاً.']);
        }

        if ($reference === null || preg_match('/^[A-Z0-9]{4,40}$/', $reference) !== 1) {
            throw ValidationException::withMessages(['reference' => 'رقم الحوالة إجباري: أحرف إنجليزية وأرقام، من 4 خانات إلى 40.']);
        }

        $this->ensureReferenceIsFree($transferMethod, $reference);
    }

    private function ensureReferenceIsFree(?TransferMethod $transferMethod, string $reference): void
    {
        if ($transferMethod === null) {
            return;
        }

        $used = $this->paymentWithReference($transferMethod, $reference);

        if ($used !== null) {
            $where = $used->invoices->isNotEmpty() ? ' في الفاتورة '.$used->invoices->pluck('number')->implode('، ') : '';

            throw ValidationException::withMessages([
                'reference' => "رقم الحوالة {$used->reference} استُخدم في {$transferMethod->name}{$where} بتاريخ {$used->received_at->format('Y-m-d H:i')}. لا تُقبل الحوالة نفسها مرتين.",
            ]);
        }
    }

    /** Public for screens that check an amount before their review step; receive() checks it again. */
    public function ensureValidAmount(string $amount, string $field = 'amount'): void
    {
        $valid = preg_match('/^\d{1,6}(\.\d{1,2})?$/', $amount) === 1
            && bccomp($amount, '0', 2) > 0
            && bccomp($amount, self::MAX_AMOUNT, 2) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                $field => 'المبلغ رقم أكبر من صفر وحتى '.Money::format(self::MAX_AMOUNT).'، بخانتين عشريتين على الأكثر.',
            ]);
        }
    }
}
