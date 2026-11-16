<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SupplierPaymentMethod;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\RoleService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\StockCountService;
use App\Services\SupplierPaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The refusals the services give that no screen test reaches: a request
 * token that is not one, notes beyond their length, something archived,
 * a step taken in the wrong state. Each says what is wrong, under the
 * field the screen shows it on, and changes nothing.
 */
class ServiceEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $baker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
    }

    /**
     * @param  callable(): mixed  $attempt
     */
    private function assertRefusedOn(string $field, callable $attempt, ?string $saying = null): void
    {
        try {
            $attempt();
            $this->fail("Expected a refusal on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), json_encode($exception->errors(), JSON_UNESCAPED_UNICODE));

            if ($saying !== null) {
                $this->assertStringContainsString($saying, $exception->errors()[$field][0]);
            }
        }
    }

    private function activeDeposit(string $flourKg = '25'): FlourDeposit
    {
        $this->cashier->givePermissionTo(Permission::InspectFlour->value);
        Price::factory()->ofType(PriceType::BakingFeePerKg, '1.00')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();

        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->cashier, Customer::factory()->create(), $flourKg, FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->cashier, true);

        return $flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);
    }

    /** @return list<array{material_id: int, quantity: string, total: string}> */
    private function flourLine(): array
    {
        return [['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250']];
    }

    public function test_a_request_token_that_is_not_one_is_refused_before_anything_happens(): void
    {
        $deposit = FlourDeposit::factory()->create();
        $supplier = Supplier::factory()->create();
        $shelter = Customer::factory()->institution()->create();
        $bread = Product::query()->sole();

        $attempts = [
            'flour payment' => fn () => app(FlourService::class)->pay($deposit, $this->cashier, 'not-a-token', PaymentMethod::Cash),
            'flour withdrawal' => fn () => app(FlourService::class)->withdraw($deposit, $this->cashier, '1', 'not-a-token'),
            'order' => fn () => app(OrderService::class)->create($this->cashier, $shelter, $bread, now()->addDay()->format('Y-m-d H:i'), '50', '5', '', 'not-a-token'),
            'batch' => fn () => app(ProductionService::class)->record($this->baker, $bread, '50', '48', '0', [], 'not-a-token'),
            'purchase' => fn () => app(PurchaseService::class)->record($this->owner, $supplier, today()->toDateString(), $this->flourLine(), 'not-a-token'),
            'daily purchase' => fn () => app(PurchaseService::class)->recordDaily($this->cashier, $supplier, $this->flourLine(), 'not-a-token'),
            'supplier payment' => fn () => app(SupplierPaymentService::class)->pay($this->owner, $supplier, '10', SupplierPaymentMethod::OtherCash, 'not-a-token'),
        ];

        foreach ($attempts as $what => $attempt) {
            $this->assertRefusedOn('request', $attempt, 'طلب غير صالح');
        }
    }

    public function test_a_request_token_belongs_to_whoever_sent_it(): void
    {
        $token = (string) Str::uuid();
        $production = app(ProductionService::class);
        $production->record($this->baker, Product::query()->sole(), '50', '48', '0', [], $token);
        $otherBaker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        $this->assertRefusedOn('request', fn () => $production->record($otherBaker, Product::query()->sole(), '50', '48', '0', [], $token));

        $deposit = $this->activeDeposit();
        $flour = app(FlourService::class);
        $withdrawToken = (string) Str::uuid();
        $flour->withdraw($deposit, $this->cashier, '2', $withdrawToken);
        $otherCashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->assertRefusedOn('request', fn () => $flour->withdraw($deposit, $otherCashier, '2', $withdrawToken));
    }

    public function test_flour_cannot_be_priced_without_a_fee_or_at_nothing(): void
    {
        $this->cashier->givePermissionTo(Permission::InspectFlour->value);
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->cashier, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->cashier, true);

        $this->assertRefusedOn('price', fn () => $flour->quote($deposit->fresh()), 'لم تُحدَّد');

        Price::factory()->ofType(PriceType::BakingFeePerKg, '0.01')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        $tiny = $flour->receive($this->cashier, Customer::factory()->create(), '1', FlourPricingMode::PerKilogram);
        $flour->inspect($tiny, $this->cashier, true);

        $this->assertRefusedOn('flour_kg', fn () => $flour->quote($tiny->fresh()), 'صفر');
    }

    public function test_a_correction_needs_a_real_weight(): void
    {
        $deposit = $this->activeDeposit();
        $this->cashier->givePermissionTo(Permission::CorrectFlourWithdrawals->value);
        $withdrawal = app(FlourService::class)->withdraw($deposit, $this->cashier, '5', (string) Str::uuid());

        foreach (['0', 'abc', '-1'] as $weight) {
            $this->assertRefusedOn('bread_kg', fn () => app(FlourService::class)->correctWithdrawal($withdrawal, $this->cashier, $weight, 'كُتب الوزن خطأ'));
        }
    }

    public function test_flour_keeps_its_minimum_as_a_setting_when_edited(): void
    {
        $flour = Material::flour();
        $before = $flour->min_stock;

        app(MaterialService::class)->update($this->owner, $flour, $flour->name, $flour->unit->value, '999');

        $this->assertSame($before, $flour->fresh()->min_stock);
    }

    public function test_an_order_needs_a_bread_on_sale_and_notes_within_their_length(): void
    {
        $orders = app(OrderService::class);
        $shelter = Customer::factory()->institution()->create();
        $archived = Product::factory()->create(['is_active' => false]);
        $when = now()->addDay()->format('Y-m-d H:i');

        $this->assertRefusedOn('product', fn () => $orders->create($this->cashier, $shelter, $archived, $when, '50', '5', '', (string) Str::uuid()));
        $this->assertRefusedOn('notes', fn () => $orders->create($this->cashier, $shelter, Product::query()->active()->sole(), $when, '50', '5', str_repeat('م', 501), (string) Str::uuid()));
    }

    public function test_a_refund_is_never_more_than_was_paid_nor_from_a_forgotten_drawer(): void
    {
        $payments = app(PaymentService::class);
        $invoice = Invoice::factory()->create();   // paid 12.00
        $forgotten = Shift::factory()->for($this->cashier)->create(['opened_at' => now()->subDays(2)]);

        $this->assertRefusedOn('amount', fn () => DB::transaction(fn () => $payments->refund($this->owner, $invoice, '12.01', PaymentMethod::Cash, $forgotten)));
        $this->assertRefusedOn('refund_shift', fn () => DB::transaction(fn () => $payments->refund($this->owner, $invoice, '12.00', PaymentMethod::Cash, $forgotten)), 'يوم سابق');
    }

    public function test_a_batch_needs_a_bread_on_sale_and_a_bounded_list_of_materials(): void
    {
        $production = app(ProductionService::class);
        $archived = Product::factory()->create(['is_active' => false]);
        $tooMany = array_fill(0, ProductionService::MAX_MATERIALS + 1, ['material_id' => '', 'quantity' => '1']);

        $this->assertRefusedOn('product', fn () => $production->record($this->baker, $archived, '50', '48', '0', [], (string) Str::uuid()));
        $this->assertRefusedOn('materials', fn () => $production->record($this->baker, Product::query()->active()->sole(), '50', '48', '0', $tooMany, (string) Str::uuid()));
    }

    public function test_a_supplier_bill_number_has_a_length(): void
    {
        $this->assertRefusedOn('supplier_reference', fn () => app(PurchaseService::class)->record(
            $this->owner, Supplier::factory()->create(), today()->toDateString(), $this->flourLine(), (string) Str::uuid(), str_repeat('7', 51),
        ));
    }

    public function test_the_owner_role_is_never_edited_not_even_by_an_owner(): void
    {
        $ownerRole = Role::findByName(DefaultRole::Owner->value);

        $this->assertRefusedOn('role', fn () => app(RoleService::class)->update($ownerRole, 'owner', [], $this->owner), 'لا يُعدَّل');
    }

    public function test_someone_without_the_discount_permission_has_no_discount_limit(): void
    {
        $this->assertSame('0.00', app(SaleService::class)->maxDiscountPercent($this->cashier));
    }

    public function test_removing_a_logo_that_is_not_there_does_nothing(): void
    {
        app(SettingsService::class)->removeLogo($this->owner);

        $this->assertSame(0, Activity::query()->where('description', ActivityDescription::SettingsChanged->value)->count());
    }

    public function test_a_stock_count_changes_only_while_it_is_a_draft(): void
    {
        $counts = app(StockCountService::class);
        $count = $counts->start($this->owner, [Material::flour()->id]);
        $item = $count->items()->sole();
        $counts->record($this->owner, $item, '10');
        $counts->submit($this->owner, $count);

        $this->assertRefusedOn('actual', fn () => $counts->record($this->owner, $item->fresh(), '12'), 'لا تتغير كمياته');
        $this->assertRefusedOn('count', fn () => $counts->submit($this->owner, $count->fresh()));
        $this->assertRefusedOn('reason', fn () => $counts->cancel($this->owner, $count->fresh(), 'بدأته خطأ'), 'لا يُلغى');
        $this->assertRefusedOn('note', fn () => $counts->approve($this->owner, $count->fresh(), str_repeat('م', 501)));
    }

    public function test_a_supplier_payment_has_a_bounded_note_and_needs_something_owed(): void
    {
        $payments = app(SupplierPaymentService::class);
        $nothingOwed = Supplier::factory()->create(['name' => 'محل الجيران']);

        $this->assertRefusedOn('note', fn () => $payments->pay($this->owner, $nothingOwed, '10', SupplierPaymentMethod::OtherCash, (string) Str::uuid(), note: str_repeat('م', 201)));
        $this->assertRefusedOn('amount', fn () => $payments->pay($this->owner, $nothingOwed, '10', SupplierPaymentMethod::OtherCash, (string) Str::uuid()), 'لا مستحق لـ محل الجيران');
    }

    public function test_a_payment_plan_stops_where_the_money_does(): void
    {
        $supplier = Supplier::factory()->create();
        $purchases = app(PurchaseService::class);
        $older = $purchases->record($this->owner, $supplier, today()->subDay()->toDateString(), $this->flourLine(), (string) Str::uuid());
        $purchases->record($this->owner, $supplier, today()->toDateString(), $this->flourLine(), (string) Str::uuid());

        $plan = app(SupplierPaymentService::class)->plan($supplier, '100');

        $this->assertCount(1, $plan);
        $this->assertTrue($plan[0]['purchase']->is($older));
        $this->assertSame('100', $plan[0]['amount']);
        $this->assertFalse($plan[0]['settles']);
    }
}
