<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SettingKey;
use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Product $bread;

    private TransferMethod $bank;

    private SaleService $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();

        $this->bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        $this->priceBread('6.50', now()->subDay());
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->sales = app(SaleService::class);
    }

    private function priceBread(string $value, \DateTimeInterface $from): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, $value)->forProduct($this->bread)->startingAt($from)->create(['created_by' => $this->owner->id]);
    }

    private function sell(string $quantity, PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null, ?string $token = null, ?User $cashier = null): Invoice
    {
        return $this->sales->sellDirect(
            cashier: $cashier ?? $this->cashier,
            requestToken: $token ?? (string) Str::uuid(),
            quantity: $quantity,
            method: $method,
            transferMethod: $method === PaymentMethod::Transfer ? $this->bank : null,
            reference: $reference,
        );
    }

    /**
     * @param  array<string, string>  $changes
     */
    private function changeSettings(array $changes): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();

        $settings->save([...$values, ...$changes], $this->owner);
    }

    private function assertSaleRefused(string $field, callable $sale): void
    {
        try {
            $sale();
            $this->fail("A sale breaking [{$field}] was saved.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    // ---- The invoice it makes -----------------------------------------------------------

    public function test_a_cash_sale_is_priced_rounded_numbered_and_paid_in_one_go(): void
    {
        $invoice = $this->sell('1.5');

        $this->assertTrue($invoice->wasRecentlyCreated);
        $this->assertSame(1, $invoice->number);
        $this->assertSame(InvoiceType::Direct, $invoice->type);
        $this->assertSame('9.75', $invoice->subtotal);   // 1.5 × 6.50
        $this->assertSame('0.05', $invoice->rounding);   // to the 0.10 coin
        $this->assertSame('9.80', $invoice->total);
        $this->assertSame('9.80', $invoice->paid);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertNull($invoice->customer_id);
        $this->assertTrue($invoice->shift->user->is($this->cashier));
        $this->assertTrue($invoice->issuedBy->is($this->cashier));

        $item = $invoice->items()->sole();
        $this->assertSame('خبز بلدي', $item->description);
        $this->assertSame('1.500', $item->quantity);
        $this->assertSame('6.50', $item->unit_price);
        $this->assertSame('9.75', $item->total);

        $payment = $invoice->payments()->sole();
        $this->assertSame(PaymentMethod::Cash, $payment->method);
        $this->assertSame('9.80', $payment->amount);
        $this->assertSame($invoice->shift_id, $payment->shift_id);
    }

    public function test_rounding_goes_down_as_well_as_up_and_follows_the_setting(): void
    {
        $down = $this->sell('1.234');            // 8.021 → line 8.02 → 8.00
        $this->assertSame('8.02', $down->subtotal);
        $this->assertSame('-0.02', $down->rounding);
        $this->assertSame('8.00', $down->total);

        $this->changeSettings([SettingKey::RoundingStep->value => '0.50']);
        $this->assertSame('10.00', $this->sell('1.5')->total);   // 9.75 → 10.00

        $this->changeSettings([SettingKey::RoundingStep->value => '0.01']);
        $exact = $this->sell('1.5');
        $this->assertSame('9.75', $exact->total);
        $this->assertSame('0.00', $exact->rounding);
    }

    public function test_the_invoice_keeps_the_price_and_bakery_details_of_the_moment_of_sale(): void
    {
        $this->changeSettings([SettingKey::BakeryName->value => 'مخبز السلام', SettingKey::BakeryPhone->value => '0599000000']);
        $before = $this->sell('2');

        $this->priceBread('7.00', now());
        $this->changeSettings([SettingKey::BakeryName->value => 'مخبز الأمل']);
        $after = $this->sell('2');

        $this->assertSame('6.50', $before->fresh()->items()->sole()->unit_price);
        $this->assertSame('13.00', $before->fresh()->total);
        $this->assertSame('مخبز السلام', $before->fresh()->issuer['bakery_name']);
        $this->assertSame('0599000000', $before->fresh()->issuer['bakery_phone']);
        $this->assertNull($before->fresh()->issuer['bakery_address']);

        $this->assertSame('7.00', $after->items()->sole()->unit_price);
        $this->assertSame('مخبز الأمل', $after->issuer['bakery_name']);
    }

    public function test_a_transfer_sale_keeps_its_normalized_number(): void
    {
        $invoice = $this->sell('1', PaymentMethod::Transfer, 'tx-5001');

        $payment = $invoice->payments()->sole();
        $this->assertSame('TX5001', $payment->reference);

        // The invoice and its payment always sit in the same shift.
        $this->assertNotNull($invoice->shift_id);
        $this->assertSame($invoice->shift_id, $payment->shift_id);
        $this->assertTrue($payment->transferMethod->is($this->bank));
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
    }

    // ---- All or nothing ---------------------------------------------------------------------

    public function test_a_refused_payment_leaves_no_invoice_and_no_gap_in_the_numbers(): void
    {
        $this->sell('1', PaymentMethod::Transfer, 'TX5001');

        // The same transfer number again: nothing of this sale is kept.
        $this->assertSaleRefused('reference', fn () => $this->sell('1', PaymentMethod::Transfer, 'TX-5001'));

        // Cash from someone with no open shift.
        $noShift = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->assertSaleRefused('method', fn () => $this->sell('1', cashier: $noShift));

        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(2, $this->sell('1')->number);
    }

    public function test_numbers_follow_each_other_across_sales(): void
    {
        $numbers = collect(['1', '2', '1.5'])->map(fn (string $kg): int => $this->sell($kg)->number)->all();

        $this->assertSame([1, 2, 3], $numbers);
    }

    // ---- The same request twice ------------------------------------------------------------------

    public function test_the_same_request_twice_returns_the_first_invoice_instead_of_a_second(): void
    {
        $token = (string) Str::uuid();

        $first = $this->sell('2', token: $token);
        $again = $this->sell('2', token: $token);

        $this->assertTrue($again->is($first));
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(2, $this->sell('2')->number);
    }

    public function test_another_cashiers_request_token_is_refused(): void
    {
        $token = (string) Str::uuid();
        $this->sell('2', token: $token);

        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($other)->create();

        $this->assertSaleRefused('request', fn () => $this->sell('2', token: $token, cashier: $other));
        $this->assertSaleRefused('request', fn () => $this->sell('2', token: 'not-a-uuid'));
    }

    // ---- What is refused ----------------------------------------------------------------------------

    public function test_weights_are_validated(): void
    {
        foreach (['0', '-1', 'abc', '1.2345', '1000', '1e2', ''] as $quantity) {
            $this->assertSaleRefused('quantity', fn () => $this->sell($quantity));
        }

        // So small that the total rounds to nothing.
        $this->assertSaleRefused('quantity', fn () => $this->sell('0.001'));

        $this->assertSame(0, Invoice::count());
    }

    public function test_nothing_is_sold_without_a_price_or_a_product_on_sale(): void
    {
        $cake = Product::factory()->create(['name' => 'كعك']);

        try {
            $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, product: $cake);
            $this->fail('Sold without a price.');
        } catch (ValidationException $exception) {
            $this->assertSame('لم يُحدَّد سعر بيع كعك بعد.', $exception->errors()['product'][0]);
        }

        $cake->update(['is_active' => false]);
        $this->assertSaleRefused('product', fn () => $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, product: $cake));
    }

    public function test_only_those_allowed_to_sell_can_sell(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        Shift::factory()->for($monitor)->create();

        $this->expectException(AuthorizationException::class);
        $this->sell('1', cashier: $monitor);
    }

    // ---- Discounts ---------------------------------------------------------------------------------

    private function discountedSale(User $cashier, string $kg, string $discount, ?string $reason = 'زبون دائم'): Invoice
    {
        Shift::query()->firstOrCreate(['user_id' => $cashier->id, 'closed_at' => null], ['opened_at' => now(), 'opening_cash' => '0']);

        return $this->sales->sellDirect(
            cashier: $cashier,
            requestToken: (string) Str::uuid(),
            quantity: $kg,
            method: PaymentMethod::Cash,
            discount: $discount,
            discountReason: $reason,
        );
    }

    private function cashierWithDiscount(?string $maxPercent): User
    {
        $user = User::factory()->create(['max_discount_percent' => $maxPercent])->assignRole(DefaultRole::Cashier);
        $user->givePermissionTo(Permission::GiveDiscount);

        return $user;
    }

    public function test_a_discount_comes_off_before_rounding_and_is_kept_with_its_reason(): void
    {
        $invoice = $this->discountedSale($this->owner, '1.5', '0.50');   // 9.75 − 0.50 = 9.25 → 9.30

        $this->assertSame('9.75', $invoice->subtotal);
        $this->assertSame('0.50', $invoice->discount);
        $this->assertSame('زبون دائم', $invoice->discount_reason);
        $this->assertSame('0.05', $invoice->rounding);
        $this->assertSame('9.30', $invoice->total);
        $this->assertSame('9.30', $invoice->paid);
    }

    public function test_a_cashier_without_the_permission_gives_no_discount(): void
    {
        $this->assertSaleRefused('discount', fn () => $this->discountedSale($this->cashier, '2', '1.00'));
        $this->assertSame(0, Invoice::count());
    }

    public function test_each_user_stays_within_their_own_limit(): void
    {
        $limited = $this->cashierWithDiscount('10');

        // 2 kg = 13.00: 10% is 1.30.
        $this->assertSame('11.70', $this->discountedSale($limited, '2', '1.30')->total);

        try {
            $this->discountedSale($limited, '2', '1.31');
            $this->fail('A discount beyond the limit was given.');
        } catch (ValidationException $exception) {
            $this->assertSame('أقصى خصم لك 10% من الفاتورة، أي 1.30 ₪.', $exception->errors()['discount'][0]);
        }

        // The permission without a limit set allows nothing: the limit is opted in.
        $this->assertSaleRefused('discount', fn () => $this->discountedSale($this->cashierWithDiscount(null), '2', '0.10'));
    }

    public function test_a_discount_needs_a_reason_and_never_covers_the_whole_invoice(): void
    {
        $this->assertSaleRefused('discount_reason', fn () => $this->discountedSale($this->owner, '2', '1.00', null));
        $this->assertSaleRefused('discount_reason', fn () => $this->discountedSale($this->owner, '2', '1.00', 'ل'));

        // The owner has no limit, but free bread is an initiative's, not a discount.
        $this->assertSaleRefused('discount', fn () => $this->discountedSale($this->owner, '2', '13.00'));

        foreach (['-1', 'abc', '1.555'] as $discount) {
            $this->assertSaleRefused('discount', fn () => $this->discountedSale($this->owner, '2', $discount));
        }

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_discount_is_logged_as_an_exception(): void
    {
        $invoice = $this->discountedSale($this->owner, '2', '1.30');

        $activity = Activity::where('description', ActivityDescription::DiscountGiven->value)->sole();
        $rows = collect((new ActivityEntry($activity))->changes())->keyBy('label');

        $this->assertTrue($activity->subject->is($invoice));
        $this->assertSame('1.30 ₪', $rows['الخصم']['new']);
        $this->assertSame('10%', $rows['نسبة الخصم']['new']);
        $this->assertSame('زبون دائم', $rows['السبب']['new']);
    }

    // ---- Activity log -------------------------------------------------------------------------------

    public function test_an_ordinary_sale_stays_out_of_the_activity_log(): void
    {
        // The invoice itself is the record; the log keeps the exceptions.
        $this->sell('1.5', PaymentMethod::Transfer, 'tx-77');

        $this->assertSame(0, Activity::query()->where('log_name', 'sales')->count());
    }
}
