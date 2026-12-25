<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SequenceName;
use App\Enums\SettingKey;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\SubsidizedClaim;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\NationalId;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A direct sale over the counter, as one operation: everything is saved,
 * or nothing is.
 *
 * Price in force now → line total → rounding to the coin → the next
 * invoice number → the invoice and its line → the payment of the whole
 * total. If anything fails (a used transfer number, no open shift for
 * cash...), the transaction rolls back: no invoice, no payment, and the
 * number is not used up. An individual's invoice therefore never exists
 * with something left to pay.
 *
 * Each sale request carries a token (a UUID made when the sale screen is
 * ready for a new sale). The same token twice — a double click, or a
 * request resent over a shaky network — returns the invoice already
 * saved instead of making a second one.
 *
 * A sale from the paper book: while the internet was down the cashier
 * wrote sales in a numbered book, the money went into the drawer, and they
 * are entered once it is back. Each is issued at the moment it was made,
 * at the price then, into the cashier's open shift (which was open then),
 * with the number of its page; the same page twice in a shift is refused.
 * Unlike an ordinary sale it is logged: an invoice issued in the past is
 * an exception.
 */
class SaleService
{
    /** Heaviest weight one sale accepts; the screen asks to confirm far smaller ones. */
    public const string MAX_QUANTITY = '999.999';

    public function __construct(
        private readonly PriceService $prices,
        private readonly SequenceService $sequences,
        private readonly PaymentService $payments,
        private readonly SettingsService $settings,
        private readonly InitiativeBalanceService $initiatives,
    ) {}

    /**
     * Sell $quantity kilos of $product (the bakery's bread when null) and
     * take the whole total. Returns the invoice; `wasRecentlyCreated` is
     * false when this request had already been saved.
     *
     * A discount (in shekels, taken off before rounding) needs the "give a
     * discount" permission, a written reason, and stays within the cashier's
     * own limit as a percentage of the invoice; the owner has no limit. It
     * never covers the whole invoice: free bread comes from initiatives.
     *
     * From an initiative: at its subsidized price, with no discount, and
     * never more than is left of its bread. One with a daily limit per person
     * needs the buyer's ID number ($personId), which is never stored.
     */
    public function sellDirect(
        User $cashier,
        string $requestToken,
        string $quantity,
        PaymentMethod $method,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
        ?Product $product = null,
        ?string $discount = null,
        ?string $discountReason = null,
        ?Initiative $initiative = null,
        string $personId = '',
        ?CarbonImmutable $soldAt = null,
        ?string $paperReference = null,
    ): Invoice {
        Gate::forUser($cashier)->authorize(Permission::CreateSales->value);

        $this->ensureValidToken($requestToken);

        $existing = $this->alreadySaved($requestToken, $cashier);

        if ($existing !== null) {
            return $existing;
        }

        $paperReference = $this->paperSale($soldAt, $paperReference, $initiative);

        $discount = $discount !== null && trim($discount) !== '' ? trim($discount) : '0.00';
        $discountReason = $discountReason !== null && trim($discountReason) !== '' ? trim($discountReason) : null;

        ['product' => $product, 'unit_price' => $unitPrice, 'subtotal' => $lineTotal, 'discount' => $discount, 'rounding' => $rounding, 'total' => $total]
            = $this->quote($quantity, $product, $discount, $initiative, $soldAt);

        if (bccomp($discount, '0', 2) > 0) {
            $this->ensureDiscountAllowed($cashier, $discount, $lineTotal, $discountReason);
        }

        try {
            $issue = fn (): Invoice => $this->sequences->issue(
                SequenceName::Invoices,
                function (int $number) use ($cashier, $requestToken, $quantity, $method, $transferMethod, $reference, $product, $unitPrice, $lineTotal, $discount, $discountReason, $rounding, $total, $initiative, $soldAt, $paperReference): Invoice {
                    // A locking read: it sees the shift as it is now (not as the
                    // transaction first saw it), and holds it, so the invoice and
                    // its payment always land in the same shift, or in none.
                    $shift = Shift::query()->open()->where('user_id', $cashier->id)->lockForUpdate()->first();

                    if ($paperReference !== null) {
                        $this->ensurePaperSaleFits($shift, $soldAt, $paperReference);
                    }

                    $invoice = Invoice::create([
                        'number' => $number,
                        'type' => InvoiceType::Direct,
                        'status' => InvoiceStatus::Unpaid,
                        'initiative_id' => $initiative?->id,
                        'paper_reference' => $paperReference,
                        'shift_id' => $shift?->id,
                        'issued_at' => $soldAt ?? now(),
                        'issued_by' => $cashier->id,
                        'subtotal' => $lineTotal,
                        'discount' => $discount,
                        'discount_reason' => bccomp($discount, '0', 2) > 0 ? $discountReason : null,
                        'rounding' => $rounding,
                        'total' => $total,
                        'paid' => '0.00',
                        'issuer' => $this->settings->issuerSnapshot(),
                        'request_token' => $requestToken,
                    ]);

                    $invoice->items()->create([
                        'product_id' => $product->id,
                        'kind' => InvoiceItemKind::Product,
                        'description' => $initiative !== null ? "{$product->name} (مدعوم)" : $product->name,
                        'quantity' => $quantity,
                        'unit' => $product->unit,
                        'unit_price' => $unitPrice,
                        'total' => $lineTotal,
                    ]);

                    // An ordinary sale is not written to the activity log: the
                    // invoice itself is the record (who, when, what, how paid),
                    // never changed, and searchable in the invoices list. The log
                    // keeps the exceptions: cancellations, discounts, copies.
                    $this->payments->receive(
                        receiver: $cashier,
                        amount: $total,
                        method: $method,
                        allocations: [$invoice->id => $total],
                        transferMethod: $transferMethod,
                        reference: $reference,
                        logged: false,
                        receivedAt: $soldAt,
                    );

                    if ($paperReference !== null) {
                        ActivityLog::record(ActivityDescription::PaperSaleEntered, $invoice, [
                            'attributes' => [
                                'number' => (string) $invoice->number,
                                'paper_reference' => $paperReference,
                                'sold_at' => $invoice->issued_at->toIso8601String(),
                                'total' => $total,
                            ],
                        ], causer: $cashier);
                    }

                    // A discount is an exception, so it is logged.
                    if (bccomp($discount, '0', 2) > 0) {
                        ActivityLog::record(ActivityDescription::DiscountGiven, $invoice, [
                            'attributes' => [
                                'number' => (string) $invoice->number,
                                'subtotal' => $lineTotal,
                                'discount' => $discount,
                                'discount_percent' => $this->percentOf($discount, $lineTotal),
                                'note' => $discountReason,
                            ],
                        ], causer: $cashier);
                    }

                    return $invoice->refresh();
                },
            );

            return DB::transaction(function () use ($issue, $initiative, $quantity, $requestToken, $cashier, $personId): Invoice {
                if ($initiative === null) {
                    return $issue();
                }

                // Locked until the sale is saved: two cashiers never sell the same bread.
                $initiative = Initiative::query()->lockForUpdate()->findOrFail($initiative->id);

                // The same request may have been saved while this one waited.
                $saved = $this->alreadySaved($requestToken, $cashier);

                if ($saved !== null) {
                    return $saved;
                }

                $left = $this->initiatives->breadOf($initiative);

                if (bccomp($quantity, $left, 3) > 0) {
                    throw ValidationException::withMessages(['quantity' => "بقي من خبز {$initiative->name} ".Numbers::trimDecimal($left).' كغ فقط.']);
                }

                if ($initiative->per_person_limit_kg === null) {
                    return $issue();
                }

                $claim = $this->claimWithinLimit($initiative, $personId, $quantity);
                $invoice = $issue();
                SubsidizedClaim::create(['invoice_id' => $invoice->id, 'id_hash' => $claim]);

                return $invoice;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same request arrived twice at the same moment: the first
            // one saved, this one hit the unique token. Return the saved one.
            // (Or the same paper page, entered from two screens at once.)
            return $this->alreadySaved($requestToken, $cashier) ?? throw ($paperReference !== null
                ? ValidationException::withMessages(['paper_reference' => "الورقة {$paperReference} أُدخلت للتو في هذه الوردية."])
                : $exception);
        }
    }

    /**
     * What $quantity costs right now: the price in force, the line total,
     * and the total rounded to the coin. The sale screen shows it while the
     * cashier chooses; sellDirect() works it out again at the moment of
     * saving, from the same code.
     *
     * @param  ?Initiative  $initiative  sold at its subsidized price
     * @param  ?DateTimeInterface  $at  a sale from the paper book: the price at that moment
     * @return array{product: Product, unit_price: string, subtotal: string, discount: string, rounding: string, total: string}
     */
    public function quote(string $quantity, ?Product $product = null, string $discount = '0.00', ?Initiative $initiative = null, ?DateTimeInterface $at = null): array
    {
        $this->ensureValidQuantity($quantity);
        $this->ensureValidDiscount($discount);

        $product = $this->productOnSale($product);
        $unitPrice = $this->priceOf($product, $at)->value;

        if ($initiative !== null) {
            $unitPrice = $this->subsidizedPrice($initiative, $unitPrice);

            if (bccomp($discount, '0', 2) > 0) {
                throw ValidationException::withMessages(['discount' => 'لا خصم على البيع المدعوم: سعره مخفَّض أصلاً.']);
            }
        }

        $subtotal = InvoiceItem::lineTotal($quantity, $unitPrice);
        $afterDiscount = bcsub($subtotal, $discount, 2);
        $total = Money::roundToStep($afterDiscount, $this->settings->get(SettingKey::RoundingStep));

        if (bccomp($total, '0', 2) <= 0) {
            throw bccomp($discount, '0', 2) > 0
                ? ValidationException::withMessages(['discount' => 'الخصم يغطي الفاتورة كلها. الخبز المجاني يُوزَّع من المبادرات لا بالخصم.'])
                : ValidationException::withMessages(['quantity' => 'الوزن صغير جداً: المبلغ بعد التقريب صفر.']);
        }

        return [
            'product' => $product,
            'unit_price' => $unitPrice,
            'subtotal' => $subtotal,
            'discount' => bcadd($discount, '0', 2),
            'rounding' => bcsub($total, $afterDiscount, 2),
            'total' => $total,
        ];
    }

    /**
     * The largest discount $user may give, as a percentage of the invoice:
     * null for no limit (the owner), 0 without the permission. A user with
     * the permission and no limit set gets 0 as well: the limit is opted in.
     */
    public function maxDiscountPercent(User $user): ?string
    {
        if ($user->hasRole(DefaultRole::Owner)) {
            return null;
        }

        if (! $user->can(Permission::GiveDiscount->value)) {
            return '0.00';
        }

        return bcadd((string) ($user->max_discount_percent ?? '0'), '0', 2);
    }

    /**
     * $product, or the bakery's own one; refused when not on sale.
     */
    public function productOnSale(?Product $product = null): Product
    {
        $product ??= Product::query()->active()->orderBy('id')->first();

        if ($product === null || ! $product->is_active) {
            throw ValidationException::withMessages(['product' => 'لا يوجد منتج معروض للبيع.']);
        }

        return $product;
    }

    /**
     * The sale price of $product in force now (or at $at); refused when none is set.
     */
    public function priceOf(Product $product, ?DateTimeInterface $at = null): Price
    {
        return $this->prices->current(PriceType::BreadPerKg, $product, $at)
            ?? throw ValidationException::withMessages(['product' => "لم يُحدَّد سعر بيع {$product->name} بعد."]);
    }

    /**
     * The page number of a sale from the paper book, tidied, or null for an
     * ordinary sale. Both the moment and the page, or neither; and only an
     * ordinary sale: an initiative's bread is sold with the network up.
     */
    private function paperSale(?CarbonImmutable $soldAt, ?string $paperReference, ?Initiative $initiative): ?string
    {
        if ($soldAt === null && $paperReference === null) {
            return null;
        }

        $page = Numbers::normalizeDigits(trim((string) $paperReference));

        if (preg_match('/^[1-9]\d{0,5}$/', $page) !== 1) {
            throw ValidationException::withMessages(['paper_reference' => 'اكتب رقم الورقة في الدفتر (أرقام فقط).']);
        }

        if ($soldAt === null) {
            throw ValidationException::withMessages(['sold_at' => 'اكتب وقت البيع كما في الدفتر.']);
        }

        if ($initiative !== null) {
            throw ValidationException::withMessages(['initiative' => 'بيع الدفتر بيع عادي: خبز المبادرات يُباع والشبكة تعمل.']);
        }

        return $page;
    }

    /**
     * A sale from the paper book goes into the shift that was open when it
     * was made: the cashier's open one, opened before it. Not in the future,
     * and the same page once per shift.
     */
    private function ensurePaperSaleFits(?Shift $shift, ?CarbonImmutable $soldAt, string $page): void
    {
        if ($shift === null) {
            throw ValidationException::withMessages(['sold_at' => 'بيع الدفتر يدخل ورديتك المفتوحة، ولا وردية مفتوحة لك.']);
        }

        if ($soldAt === null || $soldAt->gt(now())) {
            throw ValidationException::withMessages(['sold_at' => 'وقت البيع لم يأتِ بعد. راجع الساعة.']);
        }

        if ($soldAt->lt($shift->opened_at)) {
            throw ValidationException::withMessages(['sold_at' => 'ورديتك فُتحت الساعة '.$shift->opened_at->format('H:i').' يوم '.$shift->opened_at->translatedFormat('j F').'، بعد وقت هذا البيع. بيع الدفتر يدخل الوردية التي كانت مفتوحة وقتها.']);
        }

        $entered = Invoice::query()->where('shift_id', $shift->id)->where('paper_reference', $page)->first();

        if ($entered !== null) {
            throw ValidationException::withMessages(['paper_reference' => "الورقة {$page} أُدخلت في هذه الوردية: الفاتورة {$entered->number}."]);
        }
    }

    /** The buyer's hash, once sure they stay within the day's limit. A cancelled sale does not count. */
    private function claimWithinLimit(Initiative $initiative, string $personId, string $quantity): string
    {
        $personId = Numbers::normalizeDigits(trim($personId));

        if (! NationalId::isValid($personId)) {
            throw ValidationException::withMessages(['personId' => $personId === '' ? 'اكتب رقم هوية الزبون.' : 'رقم الهوية غير صحيح: راجع أرقامه التسعة.']);
        }

        $hash = SubsidizedClaim::hash($initiative, $personId);

        $taken = (string) InvoiceItem::query()
            ->whereIn('invoice_id', SubsidizedClaim::query()->where('id_hash', $hash)->select('invoice_id'))
            ->whereRelation('invoice', 'status', '!=', InvoiceStatus::Cancelled)
            ->sum('quantity');
        $left = bcsub((string) $initiative->per_person_limit_kg, $taken, 3);

        if (bccomp($quantity, $left, 3) > 0) {
            throw ValidationException::withMessages(['personId' => bccomp($left, '0', 3) > 0
                ? 'بقي لصاحب هذه الهوية اليوم '.Numbers::trimDecimal($left).' كغ فقط.'
                : 'أخذ صاحب هذه الهوية حصته اليوم.']);
        }

        return $hash;
    }

    /** Refused above the usual price: a slip like 25 for 2.5 would cost people more, not less. */
    private function subsidizedPrice(Initiative $initiative, string $usualPrice): string
    {
        if (! $initiative->distribution->isSold() || $initiative->subsidized_price === null) {
            throw ValidationException::withMessages(['initiative' => "خبز {$initiative->name} للتوزيع المجاني، لا للبيع."]);
        }

        if (bccomp($initiative->subsidized_price, $usualPrice, 2) > 0) {
            throw ValidationException::withMessages([
                'initiative' => "سعر {$initiative->name} (".Money::display($initiative->subsidized_price).') أعلى من السعر العادي. يصححه من يدير المبادرات.',
            ]);
        }

        return $initiative->subsidized_price;
    }

    /**
     * The invoice this request already made, if any. A token belongs to the
     * cashier who made it: someone else's token is refused, not returned.
     */
    private function alreadySaved(string $requestToken, User $cashier): ?Invoice
    {
        $invoice = Invoice::query()->where('request_token', $requestToken)->first();

        if ($invoice !== null && $invoice->issued_by !== $cashier->id) {
            throw ValidationException::withMessages(['request' => 'طلب بيع غير صالح. أعد تحميل الصفحة.']);
        }

        return $invoice;
    }

    private function ensureValidToken(string $requestToken): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب بيع غير صالح. أعد تحميل الصفحة.']);
        }
    }

    private function ensureDiscountAllowed(User $cashier, string $discount, string $subtotal, ?string $reason): void
    {
        if (! $cashier->can(Permission::GiveDiscount->value)) {
            throw ValidationException::withMessages(['discount' => 'لا تملك صلاحية إعطاء خصم.']);
        }

        if ($reason === null || mb_strlen($reason) < 3 || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages(['discount_reason' => 'اكتب سبب الخصم (من 3 أحرف حتى 200).']);
        }

        $max = $this->maxDiscountPercent($cashier);

        // discount / subtotal × 100 <= max, compared without dividing: discount × 100 <= subtotal × max.
        if ($max !== null && bccomp(bcmul($discount, '100', 4), bcmul($subtotal, $max, 4), 4) > 0) {
            $allowed = bcdiv(bcmul($subtotal, $max, 4), '100', 2);

            throw ValidationException::withMessages([
                'discount' => 'أقصى خصم لك '.Numbers::trimDecimal($max).'% من الفاتورة، أي '.Money::display($allowed).'.',
            ]);
        }
    }

    /** "12.5": the discount as a percentage of the subtotal, for the log. */
    private function percentOf(string $discount, string $subtotal): string
    {
        return Numbers::trimDecimal(bcround(bcdiv(bcmul($discount, '100', 6), $subtotal, 6), 2));
    }

    private function ensureValidDiscount(string $discount): void
    {
        if (preg_match('/^\d{1,6}(\.\d{1,2})?$/', $discount) !== 1) {
            throw ValidationException::withMessages(['discount' => 'الخصم مبلغ بالشيكل، بخانتين عشريتين على الأكثر.']);
        }
    }

    private function ensureValidQuantity(string $quantity): void
    {
        $valid = preg_match('/^\d{1,3}(\.\d{1,3})?$/', $quantity) === 1
            && bccomp($quantity, '0', 3) > 0
            && bccomp($quantity, self::MAX_QUANTITY, 3) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                'quantity' => 'الوزن رقم أكبر من صفر وحتى '.self::MAX_QUANTITY.' كغ، بثلاث خانات عشرية على الأكثر.',
            ]);
        }
    }
}
