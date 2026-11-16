<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\QualityRating;
use App\Enums\SupplierPaymentMethod;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\DrawerMovement;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\OrderService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockCountService;
use App\Services\SupplierPaymentService;
use App\Support\ActivityEntry;
use App\Support\ActivityLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * The models themselves: every relation points at the right rows (so a
 * report built on them later reads true figures), a record that is final
 * refuses a change even through the model, and the activity log names
 * what each entry is about.
 */
class ModelIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->bread = Product::query()->sole();
        $this->actingAs($this->owner);
    }

    public function test_a_sale_links_its_shift_line_payment_and_allocation_both_ways(): void
    {
        $price = Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        $shift = app(ShiftService::class)->open($this->owner, '100');
        $invoice = app(SaleService::class)->sellDirect($this->owner, (string) Str::uuid(), '2', PaymentMethod::Cash);
        $payment = $invoice->payments()->sole();
        $allocation = $invoice->allocations()->sole();

        $this->assertTrue($invoice->items()->sole()->product->is($this->bread));
        $this->assertTrue($allocation->invoice->is($invoice));
        $this->assertTrue($allocation->payment->is($payment));
        $this->assertNull($payment->customer);   // a passer-by
        $this->assertTrue($shift->payments()->sole()->is($payment));
        $this->assertTrue($shift->invoices()->sole()->is($invoice));
        $this->assertTrue($this->bread->prices()->sole()->is($price));
    }

    public function test_a_cancelled_paid_purchase_links_its_movements_items_and_refund(): void
    {
        $supplier = Supplier::factory()->create();
        $purchase = app(PurchaseService::class)->record($this->owner, $supplier, today()->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250'],
        ], (string) Str::uuid());
        app(SupplierPaymentService::class)->pay($this->owner, $supplier, '250', SupplierPaymentMethod::OtherCash, (string) Str::uuid(), $purchase);
        app(PurchaseService::class)->cancel($this->owner, $purchase->fresh(), 'سُجّلت مرتين بالخطأ', SupplierPaymentMethod::OtherCash);

        $refund = SupplierRefund::query()->sole();
        $this->assertTrue($refund->purchase->is($purchase));
        $this->assertTrue($refund->supplier->is($supplier));
        $this->assertTrue($purchase->items()->sole()->purchase->is($purchase));
        $this->assertSame(['in', 'out'], $purchase->stockMovements()->orderBy('id')->pluck('direction')->map(fn ($direction) => $direction->value)->all());
        $this->assertTrue(StockMovement::query()->first()->material->is(Material::flour()));
    }

    public function test_counts_batches_drawer_moves_and_corrections_link_back(): void
    {
        $count = app(StockCountService::class)->start($this->owner, [Material::flour()->id]);
        $this->assertTrue($count->items()->sole()->stockCount->is($count));

        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');
        $batch = app(ProductionService::class)->record($this->owner, $this->bread, '50', '48', '0', [['material_id' => (string) $yeast->id, 'quantity' => '0.5']], (string) Str::uuid());
        $this->assertTrue($batch->materials()->sole()->batch->is($batch));

        $move = DrawerMovement::factory()->create();
        $this->assertTrue($move->shift->is($move->shift()->first()));

        Price::factory()->ofType(PriceType::BakingFeePerKg, '1.00')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        app(ShiftService::class)->open($this->owner, '100');
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->owner, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->owner, true);
        $flour->pay($deposit, $this->owner, (string) Str::uuid(), PaymentMethod::Cash);
        $withdrawal = $flour->withdraw($deposit->fresh(), $this->owner, '5', (string) Str::uuid());
        $reversal = $flour->correctWithdrawal($withdrawal, $this->owner, '5', 'كُتب الوزن خطأ');

        $this->assertTrue($reversal->withdrawal->is($withdrawal));
    }

    public function test_an_order_links_its_bread_people_and_invoice(): void
    {
        $shelter = Customer::factory()->institution()->create();
        $orders = app(OrderService::class);
        $cancelled = $orders->create($this->owner, $shelter, $this->bread, now()->addDay()->format('Y-m-d H:i'), '50', '5', '', (string) Str::uuid());
        $orders->cancel($this->owner, $cancelled, 'المؤسسة ألغت الطلب');

        $this->assertTrue($cancelled->product->is($this->bread));
        $this->assertTrue($cancelled->createdBy->is($this->owner));
        $this->assertTrue($cancelled->fresh()->cancelledBy->is($this->owner));

        // Delivery comes in 6.3; until then its columns are set directly.
        $delivered = Order::factory()->create(['customer_id' => $shelter->id]);
        $invoice = Invoice::factory()->forInstitution($shelter)->create();
        DB::table('orders')->where('id', $delivered->id)->update(['status' => OrderStatus::Delivered->value, 'invoice_id' => $invoice->id, 'delivered_at' => now(), 'delivered_by' => $this->owner->id]);

        $this->assertTrue($delivered->fresh()->invoice->is($invoice));
    }

    public function test_a_final_record_refuses_a_change_even_through_its_model(): void
    {
        // The purchase first: once baking uses its flour, it can no longer be cancelled.
        $purchase = app(PurchaseService::class)->record($this->owner, Supplier::factory()->create(), today()->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250'],
        ], (string) Str::uuid());
        app(PurchaseService::class)->cancel($this->owner, $purchase, 'سُجّلت مرتين بالخطأ');

        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $batch = app(ProductionService::class)->record($this->owner, $this->bread, '50', '48', '0', [], (string) Str::uuid());
        app(ProductionService::class)->verify($monitor, $batch, QualityRating::Good);

        $count = app(StockCountService::class)->start($this->owner, [Material::flour()->id]);
        app(StockCountService::class)->cancel($this->owner, $count, 'بدأته بالخطأ');

        Price::factory()->ofType(PriceType::BakingFeePerKg, '1.00')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        app(ShiftService::class)->open($this->owner, '100');
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->owner, Customer::factory()->create(), '5', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->owner, true);
        $flour->pay($deposit, $this->owner, (string) Str::uuid(), PaymentMethod::Cash);
        $flour->withdraw($deposit->fresh(), $this->owner, '5', (string) Str::uuid());   // closes it

        foreach ([
            'a decided batch' => fn () => $batch->fresh()->update(['decision_note' => 'تعديل لاحق']),
            'a cancelled purchase' => fn () => $purchase->fresh()->update(['supplier_reference' => 'X1']),
            'a finished stock count' => fn () => $count->fresh()->update(['decision_note' => 'تعديل لاحق']),
            'a closed deposit' => fn () => $deposit->fresh()->update(['status' => FlourDepositStatus::Cancelled]),
        ] as $what => $change) {
            try {
                $change();
                $this->fail("The model let {$what} change.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_activity_log_names_invoices_batches_and_stock_counts(): void
    {
        $invoice = Invoice::factory()->create();
        $batch = app(ProductionService::class)->record($this->owner, $this->bread, '50', '48', '0', [], (string) Str::uuid());
        $count = app(StockCountService::class)->start($this->owner, [Material::flour()->id]);

        $name = fn ($subject, ActivityDescription $description): ?string => (new ActivityEntry(ActivityLog::record($description, $subject, causer: $this->owner) ?? Activity::query()->latest('id')->firstOrFail()))->subjectName();

        $this->assertSame("فاتورة {$invoice->number}", $name($invoice, ActivityDescription::InvoiceReprinted));
        $this->assertSame("دفعة الإنتاج #{$batch->id}", $name($batch, ActivityDescription::ProductionRecorded));
        $this->assertSame("الجرد #{$count->id}", $name($count, ActivityDescription::StockCountStarted));
    }
}
