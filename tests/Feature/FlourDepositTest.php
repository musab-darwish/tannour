<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\SettingKey;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\FlourService;
use App\Services\SettingsService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FlourDepositTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $monitor;

    private Customer $customer;

    private FlourService $flour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->monitor = User::factory()->create(['name' => 'المراقب'])->assignRole(DefaultRole::Monitor);
        Shift::factory()->for($this->cashier)->create();

        $this->customer = Customer::factory()->create(['name' => 'أم محمد']);

        foreach ([[PriceType::BakingFeePerKg, '1.75'], [PriceType::BakingFeePerBag, '40.00']] as [$type, $value]) {
            Price::factory()->ofType($type, $value)->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $this->owner->id]);
        }

        $this->flour = app(FlourService::class);
    }

    private function received(string $kg = '25', FlourPricingMode $mode = FlourPricingMode::PerKilogram, ?int $bags = null): FlourDeposit
    {
        return $this->flour->receive($this->cashier, $this->customer, $kg, $mode, $bags);
    }

    private function accepted(string $kg = '25', FlourPricingMode $mode = FlourPricingMode::PerKilogram, ?int $bags = null): FlourDeposit
    {
        return $this->flour->inspect($this->received($kg, $mode, $bags), $this->monitor, true);
    }

    private function pay(FlourDeposit $deposit, ?string $token = null, PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null): FlourDeposit
    {
        return $this->flour->pay(
            $deposit,
            $this->cashier,
            $token ?? (string) Str::uuid(),
            $method,
            $method === PaymentMethod::Transfer ? TransferMethod::factory()->create() : null,
            $reference,
        );
    }

    private function assertRefused(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail("Accepted something breaking [{$field}].");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    // ---- Receiving -----------------------------------------------------------------------

    public function test_received_flour_gets_its_own_receipt_number_and_waits_for_inspection(): void
    {
        $first = $this->received('25.5');
        $second = $this->received('10');

        $this->assertSame([1, 2], [$first->receipt_number, $second->receipt_number]);
        $this->assertSame(FlourDepositStatus::Pending, $first->status);
        $this->assertSame('25.500', $first->flour_kg);
        $this->assertTrue($first->receivedBy->is($this->cashier));

        // Nothing is paid and nothing enters the store yet.
        $this->assertSame(0, Invoice::count());
        $this->assertSame('0.000', app(StockService::class)->balance(Material::flour()));
    }

    public function test_weights_bags_and_the_customer_are_checked(): void
    {
        foreach (['0', '-1', 'abc', '1.0001', '10000'] as $kg) {
            $this->assertRefused('flour_kg', fn () => $this->received($kg));
        }

        $this->assertRefused('bags_count', fn () => $this->received('25', FlourPricingMode::PerBag));
        $this->assertRefused('bags_count', fn () => $this->received('25', FlourPricingMode::PerBag, 0));

        $this->customer->update(['is_active' => false]);
        $this->assertRefused('customer', fn () => $this->received('25'));

        $this->assertSame(0, FlourDeposit::count());
    }

    public function test_only_those_allowed_receive_flour(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->flour->receive($this->monitor, $this->customer, '25', FlourPricingMode::PerKilogram);
    }

    // ---- Inspecting -------------------------------------------------------------------------

    public function test_accepted_flour_waits_for_payment(): void
    {
        $deposit = $this->accepted();

        $this->assertSame(FlourDepositStatus::Accepted, $deposit->status);
        $this->assertTrue($deposit->inspectedBy->is($this->monitor));
    }

    public function test_rejected_flour_keeps_its_reason_is_logged_and_never_enters_the_store(): void
    {
        $deposit = $this->flour->inspect($this->received(), $this->monitor, false, 'مسوس');

        $this->assertSame(FlourDepositStatus::Rejected, $deposit->status);
        $this->assertSame('مسوس', $deposit->rejection_reason);
        $this->assertSame('0.000', app(StockService::class)->balance(Material::flour()));

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::FlourRejected->value)->sole());
        $this->assertSame('إيصال طحين 1', $entry->subjectName());

        // And it cannot be paid.
        $this->assertRefused('deposit', fn () => $this->pay($deposit));
    }

    public function test_a_rejection_needs_a_reason_and_only_inspectors_inspect(): void
    {
        $deposit = $this->received();

        $this->assertRefused('rejection_reason', fn () => $this->flour->inspect($deposit, $this->monitor, false));
        $this->assertRefused('rejection_reason', fn () => $this->flour->inspect($deposit, $this->monitor, false, 'ر'));

        $this->expectException(AuthorizationException::class);
        $this->flour->inspect($deposit, $this->cashier, true);   // a cashier, by default, does not inspect
    }

    public function test_flour_is_inspected_once(): void
    {
        $deposit = $this->accepted();

        $this->assertRefused('rejection_reason', fn () => $this->flour->inspect($deposit, $this->monitor, false, 'رطب'));
    }

    // ---- Paying -----------------------------------------------------------------------------------

    public function test_paying_by_the_kilo_bills_the_fee_stores_the_flour_and_opens_the_bread(): void
    {
        $deposit = $this->pay($this->accepted('25.5'));   // 25.5 × 1.75 = 44.625 → 44.63 → 44.60

        $this->assertSame(FlourDepositStatus::Active, $deposit->status);
        $this->assertSame('44.60', $deposit->fee_total);
        $this->assertSame('1.000', $deposit->bread_ratio);
        $this->assertSame('25.500', $deposit->bread_kg_entitled);
        $this->assertSame('25.500', $deposit->bread_kg_remaining);

        $invoice = $deposit->invoice;
        $this->assertSame(InvoiceType::FlourService, $invoice->type);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertTrue($invoice->customer->is($this->customer));
        $this->assertSame('-0.03', $invoice->rounding);

        $item = $invoice->items()->sole();
        $this->assertSame(InvoiceItemKind::ServiceFee, $item->kind);
        $this->assertSame(Unit::Kilogram, $item->unit);
        $this->assertSame('أجرة خبز 25.5 كغ طحين (إيصال 1)', $item->description);

        $payment = $invoice->payments()->sole();
        $this->assertSame($invoice->shift_id, $payment->shift_id);
        $this->assertSame($this->customer->id, $payment->customer_id);

        $movement = StockMovement::query()->sole();
        $this->assertSame(StockMovementType::FlourDeposit, $movement->type);
        $this->assertTrue($movement->source->is($deposit));
        $this->assertSame('25.500', app(StockService::class)->balance(Material::flour()));
    }

    public function test_paying_by_the_bag_bills_full_bags(): void
    {
        $deposit = $this->pay($this->accepted('50', FlourPricingMode::PerBag, 2));

        $this->assertSame('80.00', $deposit->fee_total);   // 2 × 40.00

        $item = $deposit->invoice->items()->sole();
        $this->assertSame(Unit::Bag, $item->unit);
        $this->assertSame('2.000', $item->quantity);
        $this->assertSame('أجرة خبز 2 كيس طحين (إيصال 1)', $item->description);
    }

    public function test_a_bag_deposit_heavier_than_its_bags_is_flagged(): void
    {
        // The standard bag is 25 kg by default.
        $this->assertFalse($this->flour->exceedsBags('50', 2));
        $this->assertTrue($this->flour->exceedsBags('51', 2));
        $this->assertFalse($this->flour->exceedsBags('51', null));
    }

    public function test_the_bread_owed_follows_the_ratio_of_the_day_it_was_paid(): void
    {
        $before = $this->pay($this->accepted('20'));

        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, SettingKey::FlourToBreadRatio->value => '1.3'], $this->owner);

        $after = $this->pay($this->accepted('20'));

        $this->assertSame('20.000', $before->fresh()->bread_kg_entitled);   // unchanged
        $this->assertSame('26.000', $after->bread_kg_entitled);
        $this->assertSame('1.300', $after->bread_ratio);
    }

    public function test_only_accepted_flour_is_paid_and_only_once(): void
    {
        $this->assertRefused('deposit', fn () => $this->pay($this->received()));   // not inspected yet

        $deposit = $this->pay($this->accepted());
        $this->assertRefused('deposit', fn () => $this->pay($deposit));             // already active
    }

    public function test_the_same_payment_request_twice_charges_once(): void
    {
        $deposit = $this->accepted();
        $token = (string) Str::uuid();

        $this->pay($deposit, $token);
        $again = $this->pay($deposit, $token);

        $this->assertTrue($again->is($deposit));
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, StockMovement::count());

        // That token cannot pay a different deposit.
        $this->assertRefused('request', fn () => $this->pay($this->accepted(), $token));
    }

    public function test_a_refused_payment_leaves_no_invoice_no_flour_and_no_bread(): void
    {
        $deposit = $this->accepted();
        $noShift = User::factory()->create()->assignRole(DefaultRole::Cashier);

        try {
            $this->flour->pay($deposit, $noShift, (string) Str::uuid(), PaymentMethod::Cash);
            $this->fail('Cash was taken without a shift.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('method', $exception->errors());
        }

        $this->assertSame(FlourDepositStatus::Accepted, $deposit->fresh()->status);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_fee_starting_later_does_not_change_todays_payment(): void
    {
        $deposit = $this->accepted('50', FlourPricingMode::PerBag, 2);
        Price::query()->getConnection()->table('prices')->insert([
            'type' => PriceType::BakingFeePerBag->value, 'value' => '45.00', 'effective_from' => now()->addYear(),
            'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A price starting next year changes nothing today.
        $this->assertSame('80.00', $this->pay($deposit)->fee_total);
    }
}
