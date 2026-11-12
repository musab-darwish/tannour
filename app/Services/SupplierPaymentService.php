<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Paying suppliers. A payment goes to one purchase, or, paid to the
 * supplier, to their unpaid purchases oldest first, as a bakery settles
 * its debts. Never more than what is owed: there is no credit with a
 * supplier.
 *
 * Cash from a shift's drawer comes out of that shift's expected cash (see
 * ShiftService::summary), so the count at closing still adds up. Every
 * payment goes to the activity log: it is money leaving.
 *
 * The request token works as in a sale: the same request twice pays once.
 */
class SupplierPaymentService
{
    public const string MAX_AMOUNT = '9999999.99';

    public function __construct(private readonly ShiftService $shifts) {}

    public function pay(
        User $by,
        Supplier $supplier,
        string $amount,
        SupplierPaymentMethod $method,
        string $requestToken,
        ?Purchase $purchase = null,
        ?Shift $shift = null,
        ?string $reference = null,
        ?string $note = null,
    ): SupplierPayment {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = SupplierPayment::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->recorded_by === $by->id ? $done : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $amount = Numbers::normalizeDigits(trim($amount));

        if (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $amount) !== 1 || bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'المبلغ أكبر من صفر، بخانتين عشريتين على الأكثر.']);
        }

        $amount = bcadd($amount, '0', 2);
        $reference = $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference((string) $reference) : null;

        if ($method === SupplierPaymentMethod::Transfer && ($reference === '' || mb_strlen((string) $reference) > 60)) {
            throw ValidationException::withMessages(['reference' => 'اكتب رقم الحوالة (حتى 60 حرفاً).']);
        }

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($note !== null && mb_strlen($note) > 200) {
            throw ValidationException::withMessages(['note' => 'الملاحظة حتى 200 حرف.']);
        }

        if ($purchase !== null && $purchase->supplier_id !== $supplier->id) {
            throw ValidationException::withMessages(['amount' => "مشتريات {$purchase->number} ليست من {$supplier->name}."]);
        }

        try {
            return DB::transaction(function () use ($by, $supplier, $amount, $method, $requestToken, $purchase, $shift, $reference, $note): SupplierPayment {
                $owed = $this->lockedOwed($supplier, $purchase);
                $due = $owed->reduce(fn (string $sum, Purchase $owing): string => bcadd($sum, $owing->due(), 2), '0.00');

                if (bccomp($amount, $due, 2) > 0) {
                    throw ValidationException::withMessages([
                        'amount' => bccomp($due, '0', 2) === 0
                            ? ($purchase !== null ? "مشتريات {$purchase->number} لا مستحق عليها." : "لا مستحق لـ {$supplier->name}.")
                            : 'المستحق '.Money::display($due).' فقط: لا يُدفع للمورد أكثر مما له.',
                    ]);
                }

                $drawer = $method === SupplierPaymentMethod::DrawerCash ? $this->drawerShift($shift, $amount) : null;

                $payment = SupplierPayment::create([
                    'supplier_id' => $supplier->id,
                    'amount' => $amount,
                    'method' => $method,
                    'shift_id' => $drawer?->id,
                    'reference' => $reference,
                    'note' => $note,
                    'paid_at' => now(),
                    'recorded_by' => $by->id,
                    'request_token' => $requestToken,
                ]);

                // Oldest first, as far as the money goes.
                $left = $amount;
                $settled = [];

                foreach ($owed as $owing) {
                    if (bccomp($left, '0', 2) <= 0) {
                        break;
                    }

                    $share = bccomp($left, $owing->due(), 2) < 0 ? $left : $owing->due();

                    if (bccomp($share, '0', 2) <= 0) {
                        continue;
                    }

                    SupplierPaymentAllocation::create(['supplier_payment_id' => $payment->id, 'purchase_id' => $owing->id, 'amount' => $share]);

                    $paid = bcadd($owing->paid, $share, 2);
                    $owing->update(['paid' => $paid, 'status' => InvoiceStatus::fromAmounts($paid, $owing->total)]);

                    $left = bcsub($left, $share, 2);
                    $settled[] = "مشتريات {$owing->number}";
                }

                ActivityLog::record(ActivityDescription::SupplierPaid, $supplier, [
                    'attributes' => [
                        'amount' => $amount,
                        'supplier_method' => $payment->methodLabel(),
                        'purchases' => implode('، ', $settled),
                        'note' => $note,
                    ],
                ], causer: $by);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = SupplierPayment::query()->where('request_token', $requestToken)->first();

            return $done !== null && $done->recorded_by === $by->id ? $done : throw $exception;
        }
    }

    /**
     * What a supplier is owed now: their unpaid purchases, oldest first.
     */
    public function due(Supplier $supplier): string
    {
        return bcadd((string) Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->sum(DB::raw('total - paid')), '0', 2);
    }

    /**
     * The purchases this payment may settle, locked so two payments at once
     * cannot both pay the same debt: the one purchase asked for, or all the
     * supplier's unpaid ones, oldest first.
     *
     * @return Collection<int, Purchase>
     */
    private function lockedOwed(Supplier $supplier, ?Purchase $purchase): Collection
    {
        $owed = Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->when($purchase !== null, fn ($query) => $query->whereKey($purchase->id))
            ->orderBy('purchased_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($purchase !== null && $owed->isEmpty()) {
            $status = Purchase::query()->findOrFail($purchase->id)->status;

            throw ValidationException::withMessages(['amount' => "مشتريات {$purchase->number} {$status->label()}، ولا يُدفع عليها."]);
        }

        return $owed;
    }

    /**
     * The drawer cash comes out of: an open shift of today, locked so its
     * closing waits for the payment, holding at least this much.
     */
    private function drawerShift(?Shift $shift, string $amount): Shift
    {
        $shift = $shift !== null ? Shift::query()->lockForUpdate()->find($shift->id) : null;

        if ($shift === null || ! $shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => 'يُدفع النقد من درج وردية مفتوحة. اختر وردية، أو اختر طريقة أخرى.']);
        }

        if ($shift->isLeftOver()) {
            throw ValidationException::withMessages(['shift' => 'هذه الوردية مفتوحة منذ يوم سابق، ولا يُصرف من درجها قبل إغلاقها.']);
        }

        $inDrawer = $this->shifts->expectedCash($shift);

        if (bccomp($amount, $inDrawer, 2) > 0) {
            throw ValidationException::withMessages(['shift' => 'في درج هذه الوردية '.Money::display($inDrawer).' فقط.']);
        }

        return $shift;
    }
}
