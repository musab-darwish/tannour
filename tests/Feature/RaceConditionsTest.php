<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SupplierPaymentMethod;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\FlourWithdrawal;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierService;
use App\Services\TransferMethodService;
use Closure;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Two identical requests at the same moment (a double tap on a slow
 * connection). Each service first looks for the request's token, or the
 * transfer number, or the name, and finds nothing; the database's unique
 * index is what stops the second one.
 *
 * The race is reproduced for real: right after the service's own check
 * runs, the same request arrives through the same service and is saved.
 * When the first then saves, the database refuses the duplicate, and the
 * service must answer as if it had been one request, or say why not.
 */
class RaceConditionsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
    }

    /**
     * Run $competitor once, right after the first query containing $sql.
     * That query is the service's "is it already there?" check.
     */
    private function raceAfter(string $sql, Closure $competitor): void
    {
        $fired = false;

        DB::listen(function (QueryExecuted $query) use ($sql, $competitor, &$fired): void {
            if ($fired || ! str_contains($query->sql, $sql)) {
                return;
            }

            $fired = true;
            $competitor();
        });
    }

    private function tokenCheck(string $table): string
    {
        return "from `{$table}` where `request_token` = ?";
    }

    public function test_a_sale_sent_twice_at_once_is_one_invoice(): void
    {
        $bread = Product::query()->sole();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();
        $token = (string) Str::uuid();
        $sell = fn (): Invoice => app(SaleService::class)->sellDirect($this->cashier, $token, '2', PaymentMethod::Cash);

        $this->raceAfter($this->tokenCheck('invoices'), $sell);

        $this->assertSame($sell()->id, Invoice::query()->sole()->id);
    }

    public function test_an_order_sent_twice_at_once_is_one_order(): void
    {
        $shelter = Customer::factory()->institution()->create();
        $token = (string) Str::uuid();
        $take = fn (): Order => app(OrderService::class)->create($this->cashier, $shelter, Product::query()->sole(), now()->addDay()->format('Y-m-d H:i'), '50', '5', '', $token);

        $this->raceAfter($this->tokenCheck('orders'), $take);

        $this->assertSame($take()->id, Order::query()->sole()->id);
    }

    public function test_a_batch_sent_twice_at_once_is_one_batch(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $token = (string) Str::uuid();
        $record = fn (): ProductionBatch => app(ProductionService::class)->record($baker, Product::query()->sole(), '50', '48', '0', [], $token);

        $this->raceAfter($this->tokenCheck('production_batches'), $record);

        $this->assertSame($record()->id, ProductionBatch::query()->sole()->id);
    }

    public function test_a_bread_count_sent_twice_at_once_is_one_count(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $token = (string) Str::uuid();
        $count = fn (): ProductCount => app(ProductCountService::class)->record($monitor, Product::query()->sole(), '20', '', '', $token);

        $this->raceAfter($this->tokenCheck('product_counts'), $count);

        $this->assertSame($count()->id, ProductCount::query()->sole()->id);
    }

    public function test_a_purchase_sent_twice_at_once_is_one_purchase(): void
    {
        $supplier = Supplier::factory()->create();
        $token = (string) Str::uuid();
        $lines = [['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250']];
        $record = fn (): Purchase => app(PurchaseService::class)->record($this->owner, $supplier, today()->toDateString(), $lines, $token);

        $this->raceAfter($this->tokenCheck('purchases'), $record);

        $this->assertSame($record()->id, Purchase::query()->sole()->id);
    }

    public function test_a_daily_purchase_sent_twice_at_once_is_one_purchase(): void
    {
        Shift::factory()->for($this->cashier)->create(['opening_cash' => '500.00']);
        $supplier = Supplier::factory()->create();
        $token = (string) Str::uuid();
        $lines = [['material_id' => Material::flour()->id, 'quantity' => '10', 'total' => '25']];
        $buy = fn (): Purchase => app(PurchaseService::class)->recordDaily($this->cashier, $supplier, $lines, $token);

        $this->raceAfter($this->tokenCheck('purchases'), $buy);

        $this->assertSame($buy()->id, Purchase::query()->sole()->id);
    }

    public function test_a_supplier_payment_sent_twice_at_once_is_one_payment(): void
    {
        $supplier = Supplier::factory()->create();
        app(PurchaseService::class)->record($this->owner, $supplier, today()->toDateString(), [['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250']], (string) Str::uuid());
        $token = (string) Str::uuid();
        $pay = fn (): SupplierPayment => app(SupplierPaymentService::class)->pay($this->owner, $supplier, '100', SupplierPaymentMethod::OtherCash, $token);

        $this->raceAfter($this->tokenCheck('supplier_payments'), $pay);

        $this->assertSame($pay()->id, SupplierPayment::query()->sole()->id);
    }

    public function test_paying_and_withdrawing_flour_twice_at_once_happens_once(): void
    {
        $this->cashier->givePermissionTo(Permission::InspectFlour->value);
        Price::factory()->ofType(PriceType::BakingFeePerKg, '1.00')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->cashier, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->cashier, true);

        $payToken = (string) Str::uuid();
        $pay = fn (): FlourDeposit => $flour->pay($deposit, $this->cashier, $payToken, PaymentMethod::Cash);
        $this->raceAfter($this->tokenCheck('invoices'), $pay);
        $pay();
        $this->assertSame(1, Invoice::count());

        $withdrawToken = (string) Str::uuid();
        $withdraw = fn (): FlourWithdrawal => $flour->withdraw($deposit->fresh(), $this->cashier, '5', $withdrawToken);
        $this->raceAfter($this->tokenCheck('flour_withdrawals'), $withdraw);

        $this->assertSame($withdraw()->id, FlourWithdrawal::query()->sole()->id);
        $this->assertSame('20.000', $deposit->fresh()->bread_kg_remaining);
    }

    public function test_one_transfer_number_used_twice_at_once_is_refused_the_second_time(): void
    {
        $bank = TransferMethod::factory()->create();
        [$first, $second] = Invoice::factory()->forInstitution()->count(2)->create();
        $payments = app(PaymentService::class);

        $this->raceAfter('from `payments` where `transfer_method_id` = ?', fn () => $payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$second->id => '12.00'], $bank, 'TX777'));

        try {
            $payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$first->id => '12.00'], $bank, 'TX777');
            $this->fail('The same transfer was accepted twice.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('لا تُقبل الحوالة نفسها مرتين', $exception->errors()['reference'][0]);
        }

        $this->assertSame('0.00', $first->fresh()->paid);
    }

    public function test_a_refund_by_a_transfer_number_taken_at_the_same_moment_is_refused(): void
    {
        $bank = TransferMethod::factory()->create();
        $paid = Invoice::factory()->forInstitution()->create();
        $payments = app(PaymentService::class);
        $payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$paid->id => '12.00'], $bank, 'TX100');
        $other = Invoice::factory()->forInstitution()->create();

        $this->raceAfter('from `payments` where `transfer_method_id` = ?', fn () => $payments->receive($this->cashier, '12.00', PaymentMethod::Transfer, [$other->id => '12.00'], $bank, 'RF200'));

        try {
            DB::transaction(fn () => $payments->refund($this->owner, $paid->fresh(), '12.00', PaymentMethod::Transfer, transferMethod: $bank, reference: 'RF200'));
            $this->fail('A refund reused a transfer number.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }

        $this->assertSame('12.00', $paid->fresh()->paid);
    }

    public function test_two_shifts_opened_at_once_for_one_cashier_leave_one(): void
    {
        $shifts = app(ShiftService::class);

        $this->raceAfter('from `shifts` where `closed_at` is null and `user_id` = ?', fn () => $shifts->open($this->cashier, '100'));

        try {
            $shifts->open($this->cashier, '100');
            $this->fail('A second shift was opened.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('opening_cash', $exception->errors());
        }
    }

    public function test_the_same_name_added_twice_at_once_is_refused_the_second_time(): void
    {
        $cases = [
            'suppliers' => fn () => app(SupplierService::class)->create($this->owner, 'مطحنة القدس'),
            'transfer_methods' => fn () => app(TransferMethodService::class)->create($this->owner, 'جوال باي'),
            'materials' => fn () => app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0'),
        ];

        foreach ($cases as $table => $add) {
            $this->raceAfter("from `{$table}` where `name` = ?", $add);

            try {
                $add();
                $this->fail("{$table}: the same name was added twice.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('name', $exception->errors());
            }
        }

        $this->assertSame(1, Supplier::query()->where('name', 'مطحنة القدس')->count());
        $this->assertSame(1, TransferMethod::query()->where('name', 'جوال باي')->count());
        $this->assertSame(1, Material::query()->where('name', 'خميرة')->count());
    }
}
