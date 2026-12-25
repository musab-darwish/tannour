<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\FlourDepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cancelling an invoice. It is never deleted: it keeps its number, says
 * "ملغاة", and records who cancelled it, when and why.
 *
 * Whatever it was paid is given back in the same operation, as a refund
 * linked to it (cash out of an open shift's drawer, or a transfer). The
 * refund comes first and the cancellation second: the database lets
 * nothing change on a cancelled invoice, its paid amount included. An
 * institution's invoice may instead give it back as the institution's
 * credit, with no money moving (the choice by default on its screen).
 *
 * Cancelling undoes what the invoice did. A flour-service invoice opened a
 * customer's deposit: it is cancelled only while no bread was taken from
 * it, and then the deposit is cancelled too and the flour goes back to the
 * customer, out of the store. An institution's invoice closed its order:
 * the order is ready again, to be delivered with the right weight.
 */
class CancellationService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly StockService $stock,
        private readonly OrderService $orders,
    ) {}

    public function cancel(
        Invoice $invoice,
        User $canceller,
        string $reason,
        ?PaymentMethod $refundMethod = null,
        ?Shift $refundShift = null,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
    ): Invoice {
        Gate::forUser($canceller)->authorize(Permission::CancelInvoices->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($invoice, $canceller, $reason, $refundMethod, $refundShift, $transferMethod, $reference): Invoice {
            // The deposit or the order before the invoice: the order paying and delivering lock them in.
            $deposit = FlourDeposit::query()->where('invoice_id', $invoice->id)->lockForUpdate()->first();
            $order = Order::query()->where('invoice_id', $invoice->id)->lockForUpdate()->first();

            // An institution's credit may change: its row before the invoice, as delivery and applyCredit() lock them.
            if ($invoice->type === InvoiceType::Institution && $invoice->customer_id !== null) {
                Customer::query()->lockForUpdate()->find($invoice->customer_id);
            }

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($invoice->isCancelled()) {
                throw ValidationException::withMessages(['reason' => "الفاتورة {$invoice->number} ملغاة من قبل."]);
            }

            if ($deposit !== null) {
                $this->ensureDepositCanBeCancelled($deposit);
            }

            // A transfer nobody has confirmed yet: settle it first, or the
            // money may still arrive for an invoice that no longer exists.
            if ($invoice->payments()->where('status', PaymentStatus::Pending)->exists()) {
                throw ValidationException::withMessages(['reason' => 'على الفاتورة حوالة بانتظار التأكيد. أكّدها أو ارفضها قبل الإلغاء.']);
            }

            $refund = null;
            $toCredit = null;

            if (bccomp($invoice->paid, '0', 2) > 0) {
                if ($refundMethod !== null) {
                    $refund = $this->payments->refund($canceller, $invoice, $invoice->paid, $refundMethod, $refundShift, $transferMethod, $reference);
                    $invoice->refresh();
                } elseif ($invoice->type === InvoiceType::Institution) {
                    // Nothing leaves the drawer: what it was paid is the
                    // institution's credit again (PaymentService::credit()):
                    // kept for the order again if paid ahead for it, else
                    // taken off what it owes (below), or off its next invoice.
                    $toCredit = $invoice->paid;
                } else {
                    throw ValidationException::withMessages(['refund_method' => 'الفاتورة مدفوعة: اختر كيف يُرد المبلغ.']);
                }
            }

            $invoice->update([
                'status' => InvoiceStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $canceller->id,
                'cancelled_reason' => $reason,
            ]);

            if ($deposit !== null) {
                $this->returnFlour($deposit, $canceller, $reason);
            }

            // An institution's delivery: its order is ready again, to be delivered with the right weight.
            if ($order !== null) {
                $this->orders->reopenAfterCancelledInvoice($canceller, $order, $reason);
            }

            ActivityLog::record(ActivityDescription::InvoiceCancelled, $invoice, [
                'attributes' => [
                    'number' => (string) $invoice->number,
                    'total' => $invoice->total,
                    'refund' => $refund?->amount,
                    'method' => $refund?->method->value,
                    'transfer_method' => $refund?->transferMethod?->name,
                    'reference' => $refund?->reference,
                    'credit' => $toCredit,
                    'note' => $reason,
                ],
            ], causer: $canceller);

            // Money given back as credit, and not kept for the reopened order: taken off what the institution owes at once.
            if ($toCredit !== null && $invoice->customer !== null) {
                $this->payments->applyCredit($invoice->customer, $canceller);
            }

            return $invoice;
        });
    }

    /**
     * Only a deposit nobody took bread from, and whose flour the store still
     * holds to hand back.
     */
    private function ensureDepositCanBeCancelled(FlourDeposit $deposit): void
    {
        if (! $deposit->isUntouched()) {
            throw ValidationException::withMessages([
                'reason' => in_array($deposit->status, [FlourDepositStatus::Active, FlourDepositStatus::Closed], true)
                    ? "سُحب خبز من إيصال الطحين {$deposit->receipt_number}، فلا تُلغى فاتورته."
                    : "إيصال الطحين {$deposit->receipt_number} {$deposit->status->label()}.",
            ]);
        }

        $inStore = $this->stock->balance(Material::flour());

        if (bccomp($inStore, $deposit->flour_kg, 3) < 0) {
            throw ValidationException::withMessages([
                'reason' => 'في المخزن '.Numbers::trimDecimal($inStore).' كغ طحين فقط، ولا يكفي لإرجاع '.Numbers::trimDecimal($deposit->flour_kg).' كغ للزبون.',
            ]);
        }
    }

    /** The deposit is cancelled, and its flour leaves the store back to the customer. */
    private function returnFlour(FlourDeposit $deposit, User $canceller, string $reason): void
    {
        $this->stock->record(Material::flour(), StockDirection::Out, $deposit->flour_kg, StockMovementType::FlourDepositReturn, $canceller, $deposit);

        $deposit->update([
            'status' => FlourDepositStatus::Cancelled,
            'cancelled_at' => now(),
            'cancelled_by' => $canceller->id,
            'cancelled_reason' => $reason,
        ]);

        FlourService::logCancelled($deposit, $canceller, $reason);
    }
}
