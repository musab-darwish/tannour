<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\SequenceName;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\SupplierPaymentMethod;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Recording what the bakery buys. One operation: the purchase gets the
 * bakery's own number, its lines are written as on the supplier's bill
 * (quantity and line total), and each line comes into stock. Any failure
 * leaves nothing behind: no number used, no line, no stock.
 *
 * The request token works as in a sale: the same request twice (double
 * click, resent request) records the purchase once and returns it.
 */
class PurchaseService
{
    public const int MAX_LINES = 50;

    /** Earliest purchase date accepted, counted back from today: a guard against a mistyped year. */
    public const int MAX_DAYS_BACK = 366;

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly StockService $stock,
        private readonly SupplierPaymentService $payments,
        private readonly ShiftService $shifts,
        private readonly SettingsService $settings,
    ) {}

    /**
     * "inv - ٠٠١٢" → "INV - 0012": one way of writing the same paper's number.
     */
    public static function normalizeReference(?string $reference): ?string
    {
        $reference = trim((string) preg_replace('/\s+/u', ' ', Numbers::normalizeDigits((string) $reference)));

        return $reference === '' ? null : mb_strtoupper($reference);
    }

    /**
     * @param  array<mixed>  $lines  as the screen sends them, each ['material_id', 'quantity', 'total']; checked here, whatever their shape
     */
    public function record(
        User $by,
        Supplier $supplier,
        string $purchasedOn,
        array $lines,
        string $requestToken,
        ?string $supplierReference = null,
    ): Purchase {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Purchase::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->samePurchase($done, $by);
        }

        $prepared = $this->prepare($supplier, $purchasedOn, $lines, $supplierReference);

        try {
            return DB::transaction(fn (): Purchase => $this->store($by, $supplier, $prepared, $requestToken, daily: false));
        } catch (UniqueConstraintViolationException $exception) {
            // The same request at the same moment: the first one recorded it.
            $done = Purchase::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->samePurchase($done, $by) : throw $exception;
        }
    }

    /**
     * A cashier's daily purchase: a small buy, dated today, paid at once and
     * in full out of their own drawer. One operation: the purchase, its
     * stock and the payment; a drawer that cannot pay leaves nothing.
     *
     * Never more than the "أقصى مبلغ لشراء الكاشير" setting: a bigger buy
     * goes through whoever manages purchases.
     *
     * @param  array<mixed>  $lines  as the screen sends them, each ['material_id', 'quantity', 'total']; checked here, whatever their shape
     */
    public function recordDaily(User $cashier, Supplier $supplier, array $lines, string $requestToken, ?string $supplierReference = null): Purchase
    {
        Gate::forUser($cashier)->authorize(Permission::RecordDailyPurchases->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Purchase::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->samePurchase($done, $cashier);
        }

        $prepared = $this->prepareDaily($cashier, $supplier, $lines, $supplierReference);

        try {
            return DB::transaction(function () use ($cashier, $supplier, $prepared, $requestToken): Purchase {
                // The drawer's shift first, then the materials: the order a flour
                // payment and a cancelled purchase's refund lock them in, so two at
                // once wait for each other instead of each holding what the other needs.
                Shift::query()->lockForUpdate()->findOrFail($prepared['shift']->id);

                $purchase = $this->store($cashier, $supplier, $prepared, $requestToken, daily: true);

                $this->payments->payDailyPurchase($cashier, $purchase, $prepared['shift']);

                return $purchase->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Purchase::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->samePurchase($done, $cashier) : throw $exception;
        }
    }

    /**
     * Check a daily purchase without recording it: the lines as for any
     * purchase (dated today), its total within the cashier's limit and above
     * zero, and the cashier's own drawer, open today, holding enough.
     *
     * @param  array<mixed>  $lines  as the screen sends them, each ['material_id', 'quantity', 'total']; checked here, whatever their shape
     * @return array{date: Carbon, reference: ?string, lines: list<array{material: Material, quantity: string, total: string, unit_price: string}>, total: string, shift: Shift}
     */
    public function prepareDaily(User $cashier, Supplier $supplier, array $lines, ?string $supplierReference = null): array
    {
        $shift = $this->shifts->openShiftOf($cashier);

        if ($shift === null) {
            throw ValidationException::withMessages(['shift' => 'افتح ورديتك أولاً: الشراء اليومي يُدفع من درجك.']);
        }

        if ($shift->isLeftOver()) {
            throw ValidationException::withMessages(['shift' => 'ورديتك مفتوحة منذ يوم سابق. أغلقها بعدّ النقد أولاً.']);
        }

        // Its day is the drawer's: the working day, which runs past midnight until 04:00.
        $prepared = $this->prepare($supplier, WorkDay::today()->toDateString(), $lines, $supplierReference);
        $limit = $this->settings->get(SettingKey::MaxCashierPurchase);

        if (bccomp($prepared['total'], '0', 2) <= 0) {
            throw ValidationException::withMessages(['lines' => 'إجمالي الشراء أكبر من صفر.']);
        }

        if (bccomp($prepared['total'], $limit, 2) > 0) {
            throw ValidationException::withMessages([
                'lines' => 'أقصى شراء يومي '.Money::display($limit).'. الشراء الأكبر يسجّله من يدير المشتريات.',
            ]);
        }

        $inDrawer = $this->shifts->expectedCash($shift);

        if (bccomp($prepared['total'], $inDrawer, 2) > 0) {
            throw ValidationException::withMessages(['lines' => 'في درجك '.Money::display($inDrawer).' فقط.']);
        }

        return [...$prepared, 'shift' => $shift];
    }

    /**
     * Cancel a purchase. It is never deleted: it keeps its number, says
     * "ملغاة", and records who cancelled it, when and why. What it brought
     * into stock goes back out, so it is refused if the store no longer
     * holds it (used in baking already).
     *
     * If it was paid, the supplier gives all of it back in the same
     * operation: into a shift's drawer (its expected cash goes up), outside
     * the drawer, or by transfer. The refund is written first; the database
     * refuses to cancel a paid purchase without it.
     */
    public function cancel(
        User $by,
        Purchase $purchase,
        string $reason,
        ?SupplierPaymentMethod $refundMethod = null,
        ?Shift $refundShift = null,
        ?string $reference = null,
    ): Purchase {
        Gate::forUser($by)->authorize(Permission::ManagePurchases->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $purchase, $reason, $refundMethod, $refundShift, $reference): Purchase {
            $purchase = Purchase::query()->with(['supplier', 'items.material'])->lockForUpdate()->findOrFail($purchase->id);

            if ($purchase->isCancelled()) {
                throw ValidationException::withMessages(['reason' => "مشتريات {$purchase->number} ملغاة من قبل."]);
            }

            $short = $this->shortages($purchase);

            if ($short !== []) {
                throw ValidationException::withMessages(['reason' => 'لا يكفي المخزن لإرجاع ما دخل بها: '.implode('، ', array_map(
                    fn (array $line): string => $line['material']->name.' (فيه '.Numbers::trimDecimal($line['in_store']).' من '.Numbers::trimDecimal($line['needed']).' '.$line['material']->unit->symbol().')',
                    $short,
                )).'. استُهلك في الإنتاج، فلا تُلغى.']);
            }

            // One moment for the whole cancellation: the refund is part of it,
            // so the supplier's statement never shows money back before it.
            $now = now();

            $refund = bccomp($purchase->paid, '0', 2) > 0
                ? $this->refund($by, $purchase, $refundMethod, $refundShift, $reference, $now)
                : null;

            foreach ($purchase->items->sortBy('material_id') as $item) {
                $this->stock->record($item->material, StockDirection::Out, $item->quantity, StockMovementType::PurchaseCancelled, $by, $purchase);
            }

            $purchase->update([
                'status' => InvoiceStatus::Cancelled,
                'cancelled_at' => $now,
                'cancelled_by' => $by->id,
                'cancelled_reason' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::PurchaseCancelled, $purchase, [
                'attributes' => [
                    'supplier' => $purchase->supplier->name,
                    'total' => $purchase->total,
                    'refund' => $refund?->amount,
                    'supplier_method' => $refund?->methodLabel(),
                    'note' => $reason,
                ],
            ], causer: $by);

            return $purchase;
        });
    }

    /**
     * The lines the store no longer holds enough of to send back, if any.
     *
     * @return list<array{material: Material, needed: string, in_store: string}>
     */
    public function shortages(Purchase $purchase): array
    {
        $short = [];

        foreach ($purchase->loadMissing('items.material')->items as $item) {
            $inStore = $this->stock->balance($item->material);

            if (bccomp($inStore, $item->quantity, 3) < 0) {
                $short[] = ['material' => $item->material, 'needed' => $item->quantity, 'in_store' => $inStore];
            }
        }

        return $short;
    }

    /**
     * Record what the supplier gives back for a paid purchase being
     * cancelled: all of it, and where it went.
     */
    private function refund(User $by, Purchase $purchase, ?SupplierPaymentMethod $method, ?Shift $shift, ?string $reference, CarbonInterface $at): SupplierRefund
    {
        if ($method === null) {
            throw ValidationException::withMessages(['refund_method' => 'الفاتورة مدفوعة: اختر كيف ردّ المورد المبلغ.']);
        }

        $reference = $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference((string) $reference) : null;

        if ($method === SupplierPaymentMethod::Transfer && ($reference === '' || mb_strlen((string) $reference) > 60)) {
            throw ValidationException::withMessages(['reference' => 'اكتب رقم حوالة الرد (حتى 60 حرفاً).']);
        }

        if ($method === SupplierPaymentMethod::DrawerCash) {
            $shift = $shift !== null ? Shift::query()->lockForUpdate()->find($shift->id) : null;

            if ($shift === null || ! $shift->isOpen() || $shift->isLeftOver()) {
                throw ValidationException::withMessages(['refund_shift' => 'يدخل النقد إلى درج وردية مفتوحة اليوم. اختر وردية، أو طريقة أخرى.']);
            }
        }

        return SupplierRefund::create([
            'purchase_id' => $purchase->id,
            'supplier_id' => $purchase->supplier_id,
            'amount' => $purchase->paid,
            'method' => $method,
            'shift_id' => $method === SupplierPaymentMethod::DrawerCash ? $shift->id : null,
            'reference' => $reference,
            'received_at' => $at,
            'recorded_by' => $by->id,
        ]);
    }

    /**
     * Write a checked purchase: its number, its lines, its stock, the log.
     *
     * @param  array{date: Carbon, reference: ?string, lines: list<array{material: Material, quantity: string, total: string, unit_price: string}>, total: string}  $prepared
     */
    private function store(User $by, Supplier $supplier, array $prepared, string $requestToken, bool $daily): Purchase
    {
        ['date' => $date, 'reference' => $reference, 'lines' => $lines, 'total' => $total] = $prepared;

        $purchase = $this->sequences->issue(SequenceName::Purchases, fn (int $number): Purchase => Purchase::create([
            'number' => $number,
            'supplier_id' => $supplier->id,
            'supplier_reference' => $reference,
            'purchased_on' => $date,
            'total' => $total,
            'paid' => '0.00',
            'status' => InvoiceStatus::fromAmounts('0.00', $total),
            'is_daily' => $daily,
            'recorded_by' => $by->id,
            'request_token' => $requestToken,
        ]));

        // In material order: two purchases at once lock the materials the same way round.
        foreach (collect($lines)->sortBy(fn (array $line): int => $line['material']->id) as $line) {
            $purchase->items()->create([
                'material_id' => $line['material']->id,
                'quantity' => $line['quantity'],
                'total' => $line['total'],
                'unit_price' => $line['unit_price'],
            ]);

            $this->stock->record($line['material'], StockDirection::In, $line['quantity'], StockMovementType::Purchase, $by, $purchase);
        }

        ActivityLog::record(ActivityDescription::PurchaseRecorded, $purchase, [
            'attributes' => [
                'supplier' => $supplier->name,
                'supplier_reference' => $reference,
                'lines' => (string) count($lines),
                'total' => $total,
            ],
        ], causer: $by);

        return $purchase;
    }

    /**
     * Check a purchase without recording it, and tidy it: the date, the
     * paper's number, each line with its material and price per unit, and
     * the total. The screen shows this as a review; record() runs the same
     * checks again.
     *
     * @param  array<mixed>  $lines  as the screen sends them, each ['material_id', 'quantity', 'total']; checked here, whatever their shape
     * @return array{date: Carbon, reference: ?string, lines: list<array{material: Material, quantity: string, total: string, unit_price: string}>, total: string}
     */
    public function prepare(Supplier $supplier, string $purchasedOn, array $lines, ?string $supplierReference = null): array
    {
        if (! $supplier->is_active) {
            throw ValidationException::withMessages(['supplier' => "{$supplier->name} مؤرشف. أعده إلى القائمة أولاً."]);
        }

        $date = $this->validDate($purchasedOn);
        $reference = self::normalizeReference($supplierReference);

        if ($reference !== null && mb_strlen($reference) > 50) {
            throw ValidationException::withMessages(['supplier_reference' => 'رقم فاتورة المورد حتى 50 حرفاً.']);
        }

        $lines = $this->validLines($lines);

        return [
            'date' => $date,
            'reference' => $reference,
            'lines' => $lines,
            'total' => array_reduce($lines, fn (string $sum, array $line): string => bcadd($sum, $line['total'], 2), '0.00'),
        ];
    }

    /**
     * An earlier purchase from the same supplier with the same paper's
     * number, if any: the screen warns before the same bill goes in twice.
     */
    public function sameReference(Supplier $supplier, ?string $reference): ?Purchase
    {
        $reference = self::normalizeReference($reference);

        if ($reference === null) {
            return null;
        }

        return Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->where('supplier_reference', $reference)
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->latest('id')
            ->first();
    }

    private function validDate(string $purchasedOn): Carbon
    {
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $purchasedOn, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);

        if (! $valid) {
            throw ValidationException::withMessages(['purchased_on' => 'تاريخ الشراء غير صالح.']);
        }

        $date = Carbon::createFromFormat('!Y-m-d', $purchasedOn);

        if ($date->isAfter(today())) {
            throw ValidationException::withMessages(['purchased_on' => 'تاريخ الشراء لا يكون في المستقبل.']);
        }

        if ($date->isBefore(today()->subDays(self::MAX_DAYS_BACK))) {
            throw ValidationException::withMessages(['purchased_on' => 'تاريخ الشراء أقدم من سنة. تأكد من السنة.']);
        }

        return $date;
    }

    /**
     * Each line: an active material (once per purchase), a quantity in its
     * unit, and the line's total as on the bill.
     *
     * @param  array<mixed>  $lines  as the screen sends them, each ['material_id', 'quantity', 'total']; checked here, whatever their shape
     * @return list<array{material: Material, quantity: string, total: string, unit_price: string}>
     */
    private function validLines(array $lines): array
    {
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'أدخل بنداً واحداً على الأقل، وحتى '.self::MAX_LINES.' بنداً.']);
        }

        $materials = Material::query()
            ->whereIn('id', array_filter(array_map(fn (array $line): mixed => $line['material_id'] ?? null, $lines), 'is_numeric'))
            ->get()
            ->keyBy('id');

        $valid = [];
        $seen = [];

        foreach (array_values($lines) as $i => $line) {
            $material = is_numeric($line['material_id'] ?? null) ? $materials->get((int) $line['material_id']) : null;

            if ($material === null || ! $material->is_active) {
                throw ValidationException::withMessages(["lines.{$i}.material_id" => 'اختر مادة من القائمة.']);
            }

            if (isset($seen[$material->id])) {
                throw ValidationException::withMessages(["lines.{$i}.material_id" => "{$material->name} مكررة: اجمعها في بند واحد."]);
            }

            $seen[$material->id] = true;

            $quantity = Numbers::normalizeDigits(trim((string) ($line['quantity'] ?? '')));

            if (preg_match('/^\d{1,6}(\.\d{1,3})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'الكمية رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.']);
            }

            $total = Numbers::normalizeDigits(trim((string) ($line['total'] ?? '')));

            if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $total) !== 1) {
                throw ValidationException::withMessages(["lines.{$i}.total" => 'إجمالي البند مبلغ بخانتين عشريتين على الأكثر.']);
            }

            $valid[] = [
                'material' => $material,
                'quantity' => bcadd($quantity, '0', 3),
                'total' => bcadd($total, '0', 2),
                'unit_price' => PurchaseItem::unitPrice($total, $quantity),
            ];
        }

        return $valid;
    }

    /** A token belongs to whoever sent it. */
    private function samePurchase(Purchase $done, User $by): Purchase
    {
        if ($done->recorded_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
