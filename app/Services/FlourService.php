<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\SequenceName;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\FlourWithdrawal;
use App\Models\FlourWithdrawalReversal;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Material;
use App\Models\Price;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The flour service: a customer brings flour, the bakery bakes it, the
 * customer takes the bread now or over several days. One flow for both:
 *
 *   receive (weighed, receipt number) → inspect (accept, or reject with a
 *   reason) → pay (fee in full, up front).
 *
 * Paying is one operation: the invoice, the payment, the flour entering
 * the store, and the bread balance opening. Flour that is not paid for
 * never enters the store. The bread owed is the weight times the ratio of
 * that day; a later change of the ratio does not touch it.
 */
class FlourService
{
    /** Heaviest single deposit accepted, as a guard against a slipped finger. */
    public const string MAX_FLOUR_KG = '9999.999';

    public const int MAX_BAGS = 999;

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PaymentService $payments,
        private readonly PriceService $prices,
        private readonly StockService $stock,
        private readonly SettingsService $settings,
        private readonly InitiativeBalanceService $initiatives,
    ) {}

    /**
     * Weigh in a customer's flour. It gets its receipt number now and waits
     * for inspection.
     */
    public function receive(User $by, Customer $customer, string $flourKg, FlourPricingMode $mode, ?int $bagsCount = null): FlourDeposit
    {
        Gate::forUser($by)->authorize(Permission::ManageFlourDeposits->value);

        $this->ensureValidWeight($flourKg);

        if ($mode === FlourPricingMode::PerBag && ($bagsCount === null || $bagsCount < 1 || $bagsCount > self::MAX_BAGS)) {
            throw ValidationException::withMessages(['bags_count' => 'عدد الأكياس الكاملة من 1 حتى '.self::MAX_BAGS.'.']);
        }

        if (! $customer->is_active) {
            throw ValidationException::withMessages(['customer' => "{$customer->name} مؤرشف. أعده إلى القائمة أولاً."]);
        }

        return DB::transaction(fn (): FlourDeposit => $this->sequences->issue(
            SequenceName::FlourReceipts,
            fn (int $number): FlourDeposit => FlourDeposit::create([
                'receipt_number' => $number,
                'customer_id' => $customer->id,
                'status' => FlourDepositStatus::Pending,
                'pricing_mode' => $mode,
                'bags_count' => $mode === FlourPricingMode::PerBag ? $bagsCount : null,
                'flour_kg' => $flourKg,
                'received_at' => now(),
                'received_by' => $by->id,
            ]),
        ));
    }

    /**
     * The inspector's verdict: accepted, or rejected with the reason (damp,
     * weevils, dirty...). Rejected flour goes back to the customer; it never
     * enters the store, and nothing is paid.
     */
    public function inspect(FlourDeposit $deposit, User $inspector, bool $accepted, ?string $reason = null): FlourDeposit
    {
        Gate::forUser($inspector)->authorize(Permission::InspectFlour->value);

        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        if (! $accepted && ($reason === null || mb_strlen($reason) < 3 || mb_strlen($reason) > 300)) {
            throw ValidationException::withMessages(['rejection_reason' => 'اكتب سبب الرفض (من 3 أحرف حتى 300): مسوس، رطب، غير نظيف...']);
        }

        return DB::transaction(function () use ($deposit, $inspector, $accepted, $reason): FlourDeposit {
            $deposit = FlourDeposit::query()->lockForUpdate()->findOrFail($deposit->id);

            if ($deposit->status !== FlourDepositStatus::Pending) {
                throw ValidationException::withMessages(['rejection_reason' => "الإيصال {$deposit->receipt_number} فُحص من قبل."]);
            }

            $deposit->update([
                'status' => $accepted ? FlourDepositStatus::Accepted : FlourDepositStatus::Rejected,
                'inspected_at' => now(),
                'inspected_by' => $inspector->id,
                'rejection_reason' => $accepted ? null : $reason,
            ]);

            // A rejection is an exception worth seeing in the log; an acceptance is the usual path.
            if (! $accepted) {
                ActivityLog::record(ActivityDescription::FlourRejected, $deposit, [
                    'attributes' => ['receipt' => (string) $deposit->receipt_number, 'flour_kg' => $deposit->flour_kg, 'note' => $reason],
                ], causer: $inspector);
            }

            return $deposit;
        });
    }

    /**
     * Cancel a deposit nobody paid for yet: still waiting for inspection, or
     * accepted and the customer left without paying (or the weight was typed
     * wrong, and it is received again). No money was taken and no flour
     * entered the store, so it is only marked cancelled, with the reason.
     *
     * A paid deposit is cancelled with its invoice instead (see
     * CancellationService): the fee goes back and so does the flour.
     */
    public function cancel(FlourDeposit $deposit, User $by, string $reason): FlourDeposit
    {
        Gate::forUser($by)->authorize(Permission::ManageFlourDeposits->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($deposit, $by, $reason): FlourDeposit {
            $deposit = FlourDeposit::query()->lockForUpdate()->findOrFail($deposit->id);

            if ($deposit->isActive()) {
                throw ValidationException::withMessages(['reason' => "الإيصال {$deposit->receipt_number} مدفوع: يُلغى بإلغاء فاتورة أجرته، فتُرد الأجرة معه."]);
            }

            if (! $deposit->isUnpaid()) {
                throw ValidationException::withMessages(['reason' => "الإيصال {$deposit->receipt_number} {$deposit->status->label()}، ولا يُلغى."]);
            }

            $deposit->update([
                'status' => FlourDepositStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancelled_reason' => $reason,
            ]);

            self::logCancelled($deposit, $by, $reason);

            return $deposit;
        });
    }

    /** One line in the log for every cancelled deposit, paid or not. */
    public static function logCancelled(FlourDeposit $deposit, User $by, string $reason): void
    {
        ActivityLog::record(ActivityDescription::FlourDepositCancelled, $deposit, [
            'attributes' => ['receipt' => (string) $deposit->receipt_number, 'flour_kg' => $deposit->flour_kg, 'note' => $reason],
        ], causer: $by);
    }

    /**
     * Customers' and initiatives' flour is mixed into the store, so not all
     * of it is the bakery's: what the store holds, less the flour still owed
     * back as bread (each balance ÷ the ratio of the day it was paid), less
     * what is left of the initiatives' flour, is the bakery's own.
     *
     * @return array{in_store: string, owed: string, initiatives: string, bakery: string}
     */
    public function flourHeld(): array
    {
        $inStore = $this->stock->balance(Material::flour());
        $owed = '0';

        $balances = FlourDeposit::query()
            ->where('status', FlourDepositStatus::Active)
            ->toBase()
            ->get(['bread_kg_remaining', 'bread_ratio']);

        foreach ($balances as $balance) {
            $owed = bcadd($owed, bcdiv((string) $balance->bread_kg_remaining, (string) $balance->bread_ratio, 6), 6);
        }

        $owed = bcround($owed, 3);
        $initiatives = array_reduce($this->initiatives->flour(), fn (string $sum, string $kg): string => bcadd($sum, $kg, 3), '0.000');

        return [
            'in_store' => $inStore,
            'owed' => $owed,
            'initiatives' => $initiatives,
            'bakery' => bcsub($inStore, bcadd($owed, $initiatives, 3), 3),
        ];
    }

    /**
     * Whether a by-the-bag deposit weighs more than its full bags would: the
     * customer should then be charged by the kilo instead.
     */
    public function exceedsBags(string $flourKg, ?int $bagsCount): bool
    {
        if ($bagsCount === null || $bagsCount < 1) {
            return false;
        }

        $bagsWeight = bcmul((string) $bagsCount, $this->settings->get(SettingKey::StandardBagWeightKg), 3);

        return bccomp($flourKg, $bagsWeight, 3) > 0;
    }

    /**
     * What the deposit costs now, and the bread it will open.
     *
     * @return array{price: Price, quantity: string, unit: Unit, subtotal: string, rounding: string, total: string, ratio: string, bread_kg: string}
     */
    public function quote(FlourDeposit $deposit): array
    {
        $mode = $deposit->pricing_mode;
        $price = $this->prices->current($mode->priceType())
            ?? throw ValidationException::withMessages(['price' => 'لم تُحدَّد '.$mode->priceType()->label().' بعد.']);

        [$quantity, $unit] = $mode === FlourPricingMode::PerBag
            ? [bcadd((string) $deposit->bags_count, '0', 3), Unit::Bag]
            : [$deposit->flour_kg, Unit::Kilogram];

        $subtotal = InvoiceItem::lineTotal($quantity, $price->value);
        $total = Money::roundToStep($subtotal, $this->settings->get(SettingKey::RoundingStep));

        if (bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['flour_kg' => 'الكمية صغيرة جداً: الأجرة بعد التقريب صفر.']);
        }

        $ratio = $this->settings->get(SettingKey::FlourToBreadRatio);

        return [
            'price' => $price,
            'quantity' => $quantity,
            'unit' => $unit,
            'subtotal' => $subtotal,
            'rounding' => bcsub($total, $subtotal, 2),
            'total' => $total,
            'ratio' => $ratio,
            // Rounded half up to the gram, like every weight.
            'bread_kg' => bcround(bcmul($deposit->flour_kg, $ratio, 6), 3),
        ];
    }

    /**
     * Take the fee in full and open the customer's bread balance. The
     * request token works as in a sale: the same request twice returns the
     * deposit already paid instead of charging twice.
     */
    public function pay(
        FlourDeposit $deposit,
        User $cashier,
        string $requestToken,
        PaymentMethod $method,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
    ): FlourDeposit {
        Gate::forUser($cashier)->authorize(Permission::ManageFlourDeposits->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $paidBefore = Invoice::query()->where('request_token', $requestToken)->first();

        if ($paidBefore !== null) {
            return $this->depositPaidBy($paidBefore, $deposit, $cashier);
        }

        try {
            return DB::transaction(function () use ($deposit, $cashier, $requestToken, $method, $transferMethod, $reference): FlourDeposit {
                $deposit = FlourDeposit::query()->with('customer')->lockForUpdate()->findOrFail($deposit->id);

                // The same request sent twice at once waited here for the
                // first: once it has the lock, the first has paid. Answer
                // with that payment, not with "already paid".
                $paidMeanwhile = Invoice::query()->where('request_token', $requestToken)->first();

                if ($paidMeanwhile !== null) {
                    return $this->depositPaidBy($paidMeanwhile, $deposit, $cashier);
                }

                if ($deposit->status !== FlourDepositStatus::Accepted) {
                    throw ValidationException::withMessages([
                        'deposit' => "الإيصال {$deposit->receipt_number} {$deposit->status->label()}، ولا يُدفع الآن.",
                    ]);
                }

                $quote = $this->quote($deposit);

                $invoice = $this->sequences->issue(SequenceName::Invoices, fn (int $number): Invoice => Invoice::create([
                    'number' => $number,
                    'type' => InvoiceType::FlourService,
                    'status' => InvoiceStatus::Unpaid,
                    'customer_id' => $deposit->customer_id,
                    'shift_id' => Shift::query()->open()->where('user_id', $cashier->id)->lockForUpdate()->value('id'),
                    'issued_at' => now(),
                    'issued_by' => $cashier->id,
                    'subtotal' => $quote['subtotal'],
                    'discount' => '0.00',
                    'rounding' => $quote['rounding'],
                    'total' => $quote['total'],
                    'paid' => '0.00',
                    'issuer' => $this->settings->issuerSnapshot(),
                    'request_token' => $requestToken,
                ]));

                $invoice->items()->create([
                    'product_id' => null,
                    'kind' => InvoiceItemKind::ServiceFee,
                    'description' => $deposit->pricing_mode === FlourPricingMode::PerBag
                        ? "أجرة خبز {$deposit->bags_count} كيس طحين (إيصال {$deposit->receipt_number})"
                        : 'أجرة خبز '.Numbers::trimDecimal($deposit->flour_kg)." كغ طحين (إيصال {$deposit->receipt_number})",
                    'quantity' => $quote['quantity'],
                    'unit' => $quote['unit'],
                    'unit_price' => $quote['price']->value,
                    'total' => $quote['subtotal'],
                ]);

                $this->payments->receive(
                    receiver: $cashier,
                    amount: $quote['total'],
                    method: $method,
                    allocations: [$invoice->id => $quote['total']],
                    transferMethod: $transferMethod,
                    reference: $reference,
                    customer: $deposit->customer,
                    logged: false,
                );

                // Paid: the flour joins the store, and the bread is owed.
                $this->stock->record(Material::flour(), StockDirection::In, $deposit->flour_kg, StockMovementType::FlourDeposit, $cashier, $deposit);

                $deposit->update([
                    'status' => FlourDepositStatus::Active,
                    'invoice_id' => $invoice->id,
                    'fee_total' => $quote['total'],
                    'bread_ratio' => $quote['ratio'],
                    'bread_kg_entitled' => $quote['bread_kg'],
                    'bread_kg_remaining' => $quote['bread_kg'],
                    'activated_at' => now(),
                ]);

                return $deposit;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same request at the same moment: the first one paid.
            $paidBefore = Invoice::query()->where('request_token', $requestToken)->first();

            return $paidBefore !== null ? $this->depositPaidBy($paidBefore, $deposit, $cashier) : throw $exception;
        }
    }

    /**
     * Hand out bread from a deposit's balance. Never more than what is left:
     * the deposit is locked, so two withdrawals at once cannot both take the
     * last kilos. At zero the deposit closes on its own. No invoice: the fee
     * was paid up front.
     *
     * The same request twice (double click, resent request) hands out the
     * bread once and returns the first withdrawal.
     */
    public function withdraw(FlourDeposit $deposit, User $by, string $breadKg, string $requestToken): FlourWithdrawal
    {
        Gate::forUser($by)->authorize(Permission::ManageFlourDeposits->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = FlourWithdrawal::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameWithdrawal($done, $deposit, $by);
        }

        $valid = preg_match('/^\d{1,4}(\.\d{1,3})?$/', $breadKg) === 1 && bccomp($breadKg, '0', 3) > 0;

        if (! $valid) {
            throw ValidationException::withMessages(['bread_kg' => 'وزن الخبز رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.']);
        }

        try {
            return DB::transaction(function () use ($deposit, $by, $breadKg, $requestToken): FlourWithdrawal {
                $deposit = FlourDeposit::query()->lockForUpdate()->findOrFail($deposit->id);

                if (! $deposit->isActive()) {
                    throw ValidationException::withMessages([
                        'bread_kg' => "الإيصال {$deposit->receipt_number} {$deposit->status->label()}، ولا يُسحب منه.",
                    ]);
                }

                if (bccomp($breadKg, $deposit->bread_kg_remaining, 3) > 0) {
                    throw ValidationException::withMessages([
                        'bread_kg' => 'الرصيد '.Numbers::trimDecimal($deposit->bread_kg_remaining).' كغ فقط.',
                    ]);
                }

                $remaining = bcsub($deposit->bread_kg_remaining, $breadKg, 3);

                $withdrawal = FlourWithdrawal::create([
                    'flour_deposit_id' => $deposit->id,
                    'bread_kg' => $breadKg,
                    'remaining_after' => $remaining,
                    'user_id' => $by->id,
                    'request_token' => $requestToken,
                ]);
                $finished = bccomp($remaining, '0', 3) === 0;

                $deposit->update([
                    'bread_kg_remaining' => $remaining,
                    'status' => $finished ? FlourDepositStatus::Closed : FlourDepositStatus::Active,
                    'closed_at' => $finished ? now() : null,
                ]);

                return $withdrawal;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = FlourWithdrawal::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameWithdrawal($done, $deposit, $by) : throw $exception;
        }
    }

    /**
     * Give bread back to a balance because a withdrawal was wrong (10 typed
     * instead of 1). The withdrawal stays as it was; the correction is its
     * own record, with the reason, at most once per withdrawal and never
     * more than it took. A deposit the mistake closed opens again.
     */
    public function correctWithdrawal(FlourWithdrawal $withdrawal, User $by, string $breadKg, string $reason): FlourWithdrawalReversal
    {
        Gate::forUser($by)->authorize(Permission::CorrectFlourWithdrawals->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب التصحيح (من 5 أحرف حتى 300).']);
        }

        if (preg_match('/^\d{1,4}(\.\d{1,3})?$/', $breadKg) !== 1 || bccomp($breadKg, '0', 3) <= 0) {
            throw ValidationException::withMessages(['bread_kg' => 'الوزن المُعاد رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.']);
        }

        return DB::transaction(function () use ($withdrawal, $by, $breadKg, $reason): FlourWithdrawalReversal {
            $deposit = FlourDeposit::query()->lockForUpdate()->findOrFail($withdrawal->flour_deposit_id);
            $withdrawal = FlourWithdrawal::query()->with('reversal')->findOrFail($withdrawal->id);

            if (! in_array($deposit->status, [FlourDepositStatus::Active, FlourDepositStatus::Closed], true)) {
                throw ValidationException::withMessages(['bread_kg' => "الإيصال {$deposit->receipt_number} {$deposit->status->label()}، ولا يُصحَّح."]);
            }

            if ($withdrawal->reversal !== null) {
                throw ValidationException::withMessages(['bread_kg' => 'هذا السحب صُحّح من قبل.']);
            }

            if (bccomp($breadKg, $withdrawal->bread_kg, 3) > 0) {
                throw ValidationException::withMessages(['bread_kg' => 'لا يُعاد أكثر مما سُحب ('.Numbers::trimDecimal($withdrawal->bread_kg).' كغ).']);
            }

            $reversal = FlourWithdrawalReversal::create([
                'flour_withdrawal_id' => $withdrawal->id,
                'bread_kg' => $breadKg,
                'reason' => $reason,
                'user_id' => $by->id,
            ]);

            $deposit->update([
                'bread_kg_remaining' => bcadd($deposit->bread_kg_remaining, $breadKg, 3),
                'status' => FlourDepositStatus::Active,
                'closed_at' => null,
            ]);

            ActivityLog::record(ActivityDescription::FlourWithdrawalCorrected, $deposit, [
                'old' => ['bread_kg' => $withdrawal->bread_kg],
                'attributes' => ['bread_kg' => bcsub($withdrawal->bread_kg, $breadKg, 3), 'note' => $reason],
            ], causer: $by);

            return $reversal;
        });
    }

    private function sameWithdrawal(FlourWithdrawal $done, FlourDeposit $deposit, User $by): FlourWithdrawal
    {
        if ($done->flour_deposit_id !== $deposit->id || $done->user_id !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }

    /**
     * The deposit an earlier request paid; a token is the cashier's own and
     * belongs to this deposit only.
     */
    private function depositPaidBy(Invoice $invoice, FlourDeposit $deposit, User $cashier): FlourDeposit
    {
        $paid = FlourDeposit::query()->where('invoice_id', $invoice->id)->first();

        if ($paid === null || $paid->id !== $deposit->id || $invoice->issued_by !== $cashier->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $paid;
    }

    private function ensureValidWeight(string $flourKg): void
    {
        $valid = preg_match('/^\d{1,4}(\.\d{1,3})?$/', $flourKg) === 1
            && bccomp($flourKg, '0', 3) > 0
            && bccomp($flourKg, self::MAX_FLOUR_KG, 3) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                'flour_kg' => 'وزن الطحين رقم أكبر من صفر وحتى '.self::MAX_FLOUR_KG.' كغ، بثلاث خانات عشرية على الأكثر.',
            ]);
        }
    }
}
