<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SequenceName;
use App\Enums\SettingKey;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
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
    ) {}

    /**
     * Sell $quantity kilos of $product (the bakery's bread when null) and
     * take the whole total. Returns the invoice; `wasRecentlyCreated` is
     * false when this request had already been saved.
     */
    public function sellDirect(
        User $cashier,
        string $requestToken,
        string $quantity,
        PaymentMethod $method,
        ?TransferMethod $transferMethod = null,
        ?string $reference = null,
        ?Product $product = null,
    ): Invoice {
        Gate::forUser($cashier)->authorize(Permission::CreateSales->value);

        $this->ensureValidToken($requestToken);

        $existing = $this->alreadySaved($requestToken, $cashier);

        if ($existing !== null) {
            return $existing;
        }

        ['product' => $product, 'price' => $price, 'subtotal' => $lineTotal, 'total' => $total] = $this->quote($quantity, $product);

        try {
            return DB::transaction(fn (): Invoice => $this->sequences->issue(
                SequenceName::Invoices,
                function (int $number) use ($cashier, $requestToken, $quantity, $method, $transferMethod, $reference, $product, $price, $lineTotal, $total): Invoice {
                    $invoice = Invoice::create([
                        'number' => $number,
                        'type' => InvoiceType::Direct,
                        'status' => InvoiceStatus::Unpaid,
                        'shift_id' => Shift::query()->open()->where('user_id', $cashier->id)->value('id'),
                        'issued_at' => now(),
                        'issued_by' => $cashier->id,
                        'subtotal' => $lineTotal,
                        'discount' => '0.00',
                        'rounding' => bcsub($total, $lineTotal, 2),
                        'total' => $total,
                        'paid' => '0.00',
                        'issuer' => $this->issuer(),
                        'request_token' => $requestToken,
                    ]);

                    $invoice->items()->create([
                        'product_id' => $product->id,
                        'kind' => InvoiceItemKind::Product,
                        'description' => $product->name,
                        'quantity' => $quantity,
                        'unit' => $product->unit,
                        'unit_price' => $price->value,
                        'total' => $lineTotal,
                    ]);

                    $payment = $this->payments->receive(
                        receiver: $cashier,
                        amount: $total,
                        method: $method,
                        allocations: [$invoice->id => $total],
                        transferMethod: $transferMethod,
                        reference: $reference,
                        logged: false,
                    );

                    $invoice->refresh();

                    ActivityLog::record(ActivityDescription::InvoiceIssued, $invoice, [
                        'attributes' => [
                            'number' => (string) $invoice->number,
                            'quantity' => $quantity,
                            'total' => $invoice->total,
                            'method' => $method->value,
                            'transfer_method' => $transferMethod?->name,
                            'reference' => $payment->reference,
                        ],
                    ], causer: $cashier);

                    return $invoice;
                },
            ));
        } catch (UniqueConstraintViolationException $exception) {
            // The same request arrived twice at the same moment: the first
            // one saved, this one hit the unique token. Return the saved one.
            return $this->alreadySaved($requestToken, $cashier) ?? throw $exception;
        }
    }

    /**
     * What $quantity costs right now: the price in force, the line total,
     * and the total rounded to the coin. The sale screen shows it while the
     * cashier chooses; sellDirect() works it out again at the moment of
     * saving, from the same code.
     *
     * @return array{product: Product, price: Price, subtotal: string, rounding: string, total: string}
     */
    public function quote(string $quantity, ?Product $product = null): array
    {
        $this->ensureValidQuantity($quantity);

        $product = $this->productOnSale($product);
        $price = $this->priceOf($product);

        $subtotal = InvoiceItem::lineTotal($quantity, $price->value);
        $total = Money::roundToStep($subtotal, $this->settings->get(SettingKey::RoundingStep));

        if (bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'الوزن صغير جداً: المبلغ بعد التقريب صفر.']);
        }

        return [
            'product' => $product,
            'price' => $price,
            'subtotal' => $subtotal,
            'rounding' => bcsub($total, $subtotal, 2),
            'total' => $total,
        ];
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
     * The sale price of $product in force now; refused when none is set.
     */
    public function priceOf(Product $product): Price
    {
        return $this->prices->current(PriceType::BreadPerKg, $product)
            ?? throw ValidationException::withMessages(['product' => "لم يُحدَّد سعر بيع {$product->name} بعد."]);
    }

    /**
     * The bakery's details as printed on the invoice, kept with it.
     *
     * @return array{bakery_name: string, bakery_address: ?string, bakery_phone: ?string}
     */
    private function issuer(): array
    {
        $optional = fn (SettingKey $key): ?string => $this->settings->get($key) !== '' ? $this->settings->get($key) : null;

        return [
            'bakery_name' => $this->settings->get(SettingKey::BakeryName),
            'bakery_address' => $optional(SettingKey::BakeryAddress),
            'bakery_phone' => $optional(SettingKey::BakeryPhone),
        ];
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
