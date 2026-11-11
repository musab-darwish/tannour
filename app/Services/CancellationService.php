<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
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
 * nothing change on a cancelled invoice, its paid amount included.
 */
class CancellationService
{
    public function __construct(private readonly PaymentService $payments) {}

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
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($invoice->isCancelled()) {
                throw ValidationException::withMessages(['reason' => "الفاتورة {$invoice->number} ملغاة من قبل."]);
            }

            // A transfer nobody has confirmed yet: settle it first, or the
            // money may still arrive for an invoice that no longer exists.
            if ($invoice->payments()->where('status', PaymentStatus::Pending)->exists()) {
                throw ValidationException::withMessages(['reason' => 'على الفاتورة حوالة بانتظار التأكيد. أكّدها أو ارفضها قبل الإلغاء.']);
            }

            $refund = null;

            if (bccomp($invoice->paid, '0', 2) > 0) {
                if ($refundMethod === null) {
                    throw ValidationException::withMessages(['refund_method' => 'الفاتورة مدفوعة: اختر كيف يُرد المبلغ.']);
                }

                $refund = $this->payments->refund($canceller, $invoice, $invoice->paid, $refundMethod, $refundShift, $transferMethod, $reference);
                $invoice->refresh();
            }

            $invoice->update([
                'status' => InvoiceStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $canceller->id,
                'cancelled_reason' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::InvoiceCancelled, $invoice, [
                'attributes' => [
                    'number' => (string) $invoice->number,
                    'total' => $invoice->total,
                    'refund' => $refund?->amount,
                    'method' => $refund?->method->value,
                    'transfer_method' => $refund?->transferMethod?->name,
                    'reference' => $refund?->reference,
                    'note' => $reason,
                ],
            ], causer: $canceller);

            return $invoice;
        });
    }
}
