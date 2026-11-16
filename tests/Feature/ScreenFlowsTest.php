<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\StockCountStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Flour\Receive as FlourReceive;
use App\Livewire\Flour\Show as FlourShow;
use App\Livewire\Invoices\Show as InvoiceShow;
use App\Livewire\Materials\Index as MaterialsIndex;
use App\Livewire\Materials\Show as MaterialShow;
use App\Livewire\Prices\Index as PricesIndex;
use App\Livewire\ProductCounts\Index as ProductCounts;
use App\Livewire\Production\Record as ProductionRecord;
use App\Livewire\Production\Verify as ProductionVerify;
use App\Livewire\Purchases\Create as PurchaseCreate;
use App\Livewire\Purchases\Daily as DailyPurchase;
use App\Livewire\Purchases\Show as PurchaseShow;
use App\Livewire\Sales\Counter;
use App\Livewire\Settings\Index as SettingsIndex;
use App\Livewire\Settings\TransferMethods;
use App\Livewire\Shifts\Close as ShiftClose;
use App\Livewire\Shifts\Current as CurrentShift;
use App\Livewire\StockCounts\Show as StockCountShow;
use App\Livewire\Suppliers\Index as SuppliersIndex;
use App\Models\Customer;
use App\Models\DrawerMovement;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockCountService;
use App\Services\StockService;
use App\Services\SupplierPaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The steps on the screens no other test takes: going back from a review,
 * closing a form, a button pressed out of order, and what a screen does
 * when the service refuses at the last step because something changed
 * since the review (a colleague closed the drawer, the flour was used).
 * In that last case the review closes and the reason shows under the
 * field the cashier can act on.
 */
class ScreenFlowsTest extends TestCase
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

    private function openShift(User $user, string $cash = '100'): Shift
    {
        return app(ShiftService::class)->open($user, $cash);
    }

    private function priced(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Price::factory()->ofType(PriceType::BakingFeePerKg, '1.00')->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
    }

    private function purchase(string $quantity = '100', string $total = '250'): Purchase
    {
        return app(PurchaseService::class)->record($this->owner, Supplier::factory()->create(), today()->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => $quantity, 'total' => $total],
        ], (string) Str::uuid());
    }

    private function activeDeposit(): FlourDeposit
    {
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->owner, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->owner, true);

        return $flour->pay($deposit, $this->owner, (string) Str::uuid(), PaymentMethod::Cash);
    }

    // ---- Invoices -------------------------------------------------------

    public function test_cancelling_an_invoice_can_go_back_and_closes_if_the_drawer_closed_meanwhile(): void
    {
        $this->priced();
        $shift = $this->openShift($this->owner);
        $invoice = app(SaleService::class)->sellDirect($this->owner, (string) Str::uuid(), '2', PaymentMethod::Cash);

        $page = Livewire::test(InvoiceShow::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->assertSet('cancelling', true)
            ->set('reason', 'بيع بالخطأ للتجربة')
            ->call('review')
            ->assertSet('reviewing', true)
            ->call('backToForm')
            ->assertSet('reviewing', false)
            ->call('review');

        app(ShiftService::class)->close($shift, $this->owner, '112', '0');

        $page->call('cancel')
            ->assertHasErrors('refundShiftId')
            ->assertSet('reviewing', false)
            ->call('stopCancelling')
            ->assertSet('cancelling', false);

        $this->assertFalse($invoice->fresh()->isCancelled());
    }

    public function test_a_cancelled_invoice_opens_no_cancel_form(): void
    {
        $invoice = Invoice::factory()->create(['paid' => '0.00', 'status' => 'unpaid']);
        app(CancellationService::class)->cancel($invoice, $this->owner, 'فاتورة تجربة');

        Livewire::test(InvoiceShow::class, ['invoice' => $invoice])
            ->call('startCancelling')
            ->assertSet('cancelling', false);
    }

    // ---- Shifts ---------------------------------------------------------

    public function test_closing_a_shift_can_go_back_and_stops_if_someone_else_closed_it(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $shift = $this->openShift($cashier);

        $page = Livewire::actingAs($cashier)->test(ShiftClose::class, ['shift' => $shift])
            ->set('countedCash', '100')
            ->set('cashLeft', '0')
            ->call('review')
            ->assertSet('reviewing', true)
            ->call('backToForm')
            ->assertSet('reviewing', false)
            ->call('review');

        app(ShiftService::class)->close($shift, $this->owner, '100', '0', 'أغلقها صاحب المخبز');

        $page->call('close')
            ->assertHasErrors()
            ->assertSet('reviewing', false)
            ->call('review')   // a closed shift has nothing left to review
            ->assertSet('reviewing', false);
    }

    public function test_moving_cash_without_an_open_shift_does_nothing(): void
    {
        Livewire::test(CurrentShift::class)
            ->set('drawerAmount', '50')
            ->set('drawerNote', 'تسليم لصاحب المخبز')
            ->call('moveCash')
            ->assertHasNoErrors();

        $this->assertSame(0, DrawerMovement::count());
    }

    // ---- Purchases --------------------------------------------------------

    public function test_cancelling_a_purchase_can_go_back_and_stops_if_its_flour_was_used_meanwhile(): void
    {
        $purchase = $this->purchase();

        $page = Livewire::test(PurchaseShow::class, ['purchase' => $purchase])
            ->call('reviewCancel')   // not open yet: nothing
            ->assertSet('reviewingCancel', false)
            ->call('startCancelling')
            ->set('cancelReason', 'سُجّلت مرتين بالخطأ')
            ->call('reviewCancel')
            ->assertSet('reviewingCancel', true)
            ->call('backToCancel')
            ->assertSet('reviewingCancel', false)
            ->call('reviewCancel');

        app(ProductionService::class)->record($this->owner, $this->bread, '100', '95', '0', [], (string) Str::uuid());

        $page->call('cancelPurchase')
            ->assertHasErrors('cancelReason')
            ->assertSet('reviewingCancel', false)
            ->call('stopCancelling')
            ->assertSet('cancelling', false);

        $this->assertFalse($purchase->fresh()->isCancelled());
    }

    public function test_a_cancelled_purchase_opens_no_cancel_form(): void
    {
        $purchase = $this->purchase();
        app(PurchaseService::class)->cancel($this->owner, $purchase, 'سُجّلت مرتين بالخطأ');

        Livewire::test(PurchaseShow::class, ['purchase' => $purchase])
            ->call('startCancelling')
            ->assertSet('cancelling', false);
    }

    public function test_paying_a_supplier_can_go_back_needs_a_real_drawer_and_stops_if_paid_meanwhile(): void
    {
        $purchase = $this->purchase();

        $page = Livewire::test(PurchaseShow::class, ['purchase' => $purchase])
            ->call('reviewPayment')   // not open yet: nothing
            ->assertSet('reviewingPayment', false)
            ->call('startPaying')
            ->set('payMethod', SupplierPaymentMethod::DrawerCash->value)
            ->set('payShiftId', '999999')
            ->set('payAmount', '250')
            ->call('reviewPayment')
            ->assertHasErrors('payShiftId')
            ->set('payMethod', SupplierPaymentMethod::OtherCash->value)
            ->call('reviewPayment')
            ->assertSet('reviewingPayment', true)
            ->call('backToPayment')
            ->assertSet('reviewingPayment', false)
            ->call('reviewPayment');

        app(SupplierPaymentService::class)->pay($this->owner, $purchase->supplier, '100', SupplierPaymentMethod::OtherCash, (string) Str::uuid(), $purchase);

        $page->call('pay')
            ->assertHasErrors('payAmount')
            ->assertSet('reviewingPayment', false)
            ->call('stopPaying')
            ->assertSet('paying', false);

        $this->assertSame('100.00', $purchase->fresh()->paid);
    }

    public function test_a_new_purchase_can_go_back_and_stops_if_its_material_was_archived_meanwhile(): void
    {
        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');
        $supplier = Supplier::factory()->create();

        $page = Livewire::test(PurchaseCreate::class)
            ->set('supplierId', (string) $supplier->id)
            ->set('lines.0.material_id', (string) $yeast->id)
            ->set('lines.0.quantity', '5')
            ->set('lines.0.total', '40')
            ->call('review')
            ->assertSet('reviewing', true)
            ->call('backToForm')
            ->assertSet('reviewing', false)
            ->call('review');

        app(MaterialService::class)->setActive($this->owner, $yeast, false);

        $page->call('$refresh')->assertSet('reviewing', false);   // the review no longer holds
    }

    public function test_saving_a_new_purchase_after_its_material_was_archived_is_refused(): void
    {
        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');

        $page = Livewire::test(PurchaseCreate::class)
            ->set('supplierId', (string) Supplier::factory()->create()->id)
            ->set('lines.0.material_id', (string) $yeast->id)
            ->set('lines.0.quantity', '5')
            ->set('lines.0.total', '40')
            ->call('review');

        $yeast->update(['is_active' => false]);

        $page->call('save')->assertHasErrors()->assertSet('reviewing', false);
        $this->assertSame(0, Purchase::count());
    }

    public function test_a_daily_purchase_can_go_back_and_stops_if_its_material_was_archived_meanwhile(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->openShift($cashier, '200');
        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');
        $supplier = Supplier::factory()->create();

        $page = Livewire::actingAs($cashier)->test(DailyPurchase::class)
            ->call('save')   // nothing reviewed yet: nothing saved
            ->set('supplierId', (string) $supplier->id)
            ->set('lines.0.material_id', (string) $yeast->id)
            ->set('lines.0.quantity', '1')
            ->set('lines.0.total', '8')
            ->call('review')
            ->assertSet('reviewing', true)
            ->call('backToForm')
            ->assertSet('reviewing', false)
            ->call('review');

        $yeast->update(['is_active' => false]);

        $page->call('save')->assertHasErrors()->assertSet('reviewing', false);
        $this->assertSame(0, Purchase::count());

        // Reviewed again, and the material archived again before saving: the page itself drops the review.
        $yeast->update(['is_active' => true]);
        $page->call('review')->assertSet('reviewing', true);
        $yeast->update(['is_active' => false]);
        $page->call('$refresh')->assertSet('reviewing', false);
    }

    // ---- Stock ------------------------------------------------------------

    public function test_writing_off_damage_can_go_back_and_stops_if_the_stock_was_used_meanwhile(): void
    {
        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');
        app(StockService::class)->record($yeast, StockDirection::In, '10', StockMovementType::Purchase, $this->owner);

        $page = Livewire::test(MaterialShow::class, ['material' => $yeast])
            ->set('damageQuantity', '6')
            ->set('damageReason', 'تبللت بالماء')
            ->call('reviewDamage')
            ->assertSet('reviewingDamage', true)
            ->call('backToDamage')
            ->assertSet('reviewingDamage', false)
            ->call('reviewDamage');

        app(StockService::class)->writeOff($yeast, $this->owner, '6', 'تلف آخر قبله');

        $page->call('writeOff')
            ->assertHasErrors('damageQuantity')
            ->assertSet('reviewingDamage', false);

        $this->assertSame('4.000', app(StockService::class)->balance($yeast));
    }

    public function test_the_materials_list_switches_one_off_and_saves_no_edit_it_never_opened(): void
    {
        $yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');

        Livewire::test(MaterialsIndex::class)
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->call('setActive', $yeast->id, false)
            ->assertDispatched('toast');

        $this->assertFalse($yeast->fresh()->is_active);
    }

    public function test_cancelling_a_stock_count_from_its_page_needs_a_reason(): void
    {
        $count = app(StockCountService::class)->start($this->owner, [Material::flour()->id]);

        Livewire::test(StockCountShow::class, ['count' => $count])
            ->set('cancelReason', 'لا')
            ->call('cancelCount')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'بدأته قبل وصول البضاعة')
            ->call('cancelCount')
            ->assertHasNoErrors()
            ->assertDispatched('toast');

        $this->assertSame(StockCountStatus::Cancelled, $count->fresh()->status);
    }

    // ---- Flour ------------------------------------------------------------

    public function test_withdrawing_flour_bread_can_go_back_and_stops_if_the_balance_went_meanwhile(): void
    {
        $this->priced();
        $this->openShift($this->owner);
        $deposit = $this->activeDeposit();

        $page = Livewire::test(FlourShow::class, ['deposit' => $deposit])
            ->set('breadKg', '20')
            ->call('reviewWithdrawal')
            ->assertSet('reviewingWithdrawal', true)
            ->call('backToWithdrawal')
            ->assertSet('reviewingWithdrawal', false)
            ->call('reviewWithdrawal');

        app(FlourService::class)->withdraw($deposit, $this->owner, '10', (string) Str::uuid());

        $page->call('withdraw')
            ->assertHasErrors('breadKg')
            ->assertSet('reviewingWithdrawal', false);

        $this->assertSame('15.000', $deposit->fresh()->bread_kg_remaining);
    }

    public function test_a_correction_shows_the_service_refusal_and_does_nothing_unopened(): void
    {
        $this->priced();
        $this->openShift($this->owner);
        $deposit = $this->activeDeposit();
        $withdrawal = app(FlourService::class)->withdraw($deposit, $this->owner, '5', (string) Str::uuid());

        Livewire::test(FlourShow::class, ['deposit' => $deposit])
            ->call('correct')   // no correction open: nothing
            ->assertHasNoErrors()
            ->call('startCorrecting', $withdrawal->id)
            ->set('correctionKg', '6')
            ->set('correctionReason', 'كُتب الوزن خطأ')
            ->call('correct')
            ->assertHasErrors('correctionKg')
            ->call('stopCorrecting')
            ->assertSet('correctingId', null);

        $this->assertSame('20.000', $deposit->fresh()->bread_kg_remaining);
    }

    public function test_an_accepted_deposit_with_no_fee_set_says_so_instead_of_a_price(): void
    {
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->owner, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->owner, true);

        Livewire::test(FlourShow::class, ['deposit' => $deposit])->assertSee('لم تُحدَّد');
    }

    public function test_receiving_flour_can_change_the_customer_and_never_adds_one_without_the_permission(): void
    {
        $customer = Customer::factory()->create();
        $counter = User::factory()->create()->givePermissionTo(Permission::ManageFlourDeposits->value);

        Livewire::actingAs($this->owner)->test(FlourReceive::class)
            ->call('chooseCustomer', $customer->id)
            ->assertSet('customerId', $customer->id)
            ->call('changeCustomer')
            ->assertSet('customerId', null);

        Livewire::actingAs($counter)->test(FlourReceive::class)
            ->call('startAddingCustomer')
            ->assertSet('addingCustomer', false)
            ->set('addingCustomer', true)   // forced from the browser
            ->set('newName', 'زبون جديد')
            ->set('newPhone', '0599123456')
            ->set('flourKg', '10')
            ->call('save')
            ->assertHasErrors('customer');

        $this->assertSame(1, Customer::count());
    }

    // ---- Production -------------------------------------------------------

    public function test_the_batch_form_needs_a_real_bread_and_its_cancel_needs_a_reason(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $batch = app(ProductionService::class)->record($baker, $this->bread, '50', '48', '0', [], (string) Str::uuid());

        Livewire::actingAs($baker)->test(ProductionRecord::class)
            ->call('cancel')   // nothing being cancelled: nothing
            ->assertHasNoErrors()
            ->set('productId', '999999')
            ->set('flourKg', '50')
            ->set('breadKg', '48')
            ->call('save')
            ->assertHasErrors('productId')
            ->call('startCancelling', $batch->id)
            ->set('cancelReason', 'لا')
            ->call('cancel')
            ->assertHasErrors('cancelReason');

        $this->assertSame(1, ProductionBatch::count());
    }

    public function test_the_monitor_screen_ignores_a_decision_on_no_batch(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        Livewire::actingAs($monitor)->test(ProductionVerify::class)
            ->set('qualityNote', 'محروق من الأسفل')
            ->call('verifyBad')
            ->set('rejectReason', 'الأوزان غير صحيحة')
            ->call('reject')
            ->assertHasNoErrors();
    }

    public function test_the_bread_count_resets_on_another_bread_and_needs_a_real_one(): void
    {
        Livewire::test(ProductCounts::class)
            ->set('actualKg', '5')
            ->set('productId', '999999')
            ->assertSet('actualKg', '')
            ->set('actualKg', '5')
            ->call('save')
            ->assertHasErrors('productId');
    }

    // ---- Sale, prices, settings, lists ------------------------------------

    public function test_a_sale_already_saved_under_the_same_request_says_so_and_is_not_repeated(): void
    {
        $this->priced();
        $this->openShift($this->owner);
        $page = Livewire::test(Counter::class);

        app(SaleService::class)->sellDirect($this->owner, $page->get('requestToken'), '2', PaymentMethod::Cash);

        $page->set('quantity', '2')->call('save')->assertDispatched('toast');

        $this->assertSame(1, Invoice::count());
    }

    public function test_a_price_form_saves_nothing_unopened_and_reopens_if_the_date_became_invalid(): void
    {
        Livewire::test(PricesIndex::class)
            ->call('review')   // nothing open: nothing
            ->assertSet('reviewing', false)
            ->call('startEditing', PriceType::BreadPerKg->value, $this->bread->id)
            ->set('value', '6.50')
            ->set('startMode', 'date')
            ->set('startDate', today()->addDays(3)->toDateString())
            ->call('review')
            ->assertSet('reviewing', true)
            ->set('startDate', today()->subDay()->toDateString())   // changed in the browser after the review
            ->call('save')
            ->assertHasErrors('startDate')
            ->assertSet('reviewing', false);

        $this->assertSame(0, Price::count());
    }

    public function test_a_chosen_logo_can_be_discarded_before_saving(): void
    {
        $png = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        Livewire::test(SettingsIndex::class)
            ->set('logo', $png)
            ->call('discardLogo')
            ->assertSet('logo', null);
    }

    public function test_edit_forms_never_opened_save_nothing(): void
    {
        Livewire::test(TransferMethods::class)->call('saveEdit')->assertHasNoErrors();
        Livewire::test(SuppliersIndex::class)->call('saveEdit')->assertHasNoErrors();
    }
}
