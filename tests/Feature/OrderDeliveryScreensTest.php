<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PriceType;
use App\Livewire\Invoices\Show;
use App\Livewire\Orders\Editor;
use App\Livewire\Orders\Index;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Delivering from the screens: from the orders list, at once from the
 * order form, and what the invoice and the order show afterwards.
 */
class OrderDeliveryScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $baker;

    private Customer $shelter;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Asia/Gaza'));

        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل', 'payment_terms_days' => 15]);
        $this->bread = Product::query()->sole();
    }

    private function order(string $weight = '50'): Order
    {
        return app(OrderService::class)->create($this->cashier, $this->shelter, $this->bread, '2026-11-18 12:00', $weight, '5.50', '', (string) Str::uuid());
    }

    // ---- From the list ----------------------------------------------------

    public function test_an_order_is_delivered_from_the_list_after_reviewing_the_difference(): void
    {
        $order = $this->order();

        $page = Livewire::actingAs($this->cashier)->test(Index::class)
            ->assertSee('تسليم')
            ->call('startDelivering', $order->id)
            ->assertSet('deliveredKg', '50')
            ->set('deliveredKg', '٤٧')
            ->call('reviewDelivery')
            ->assertHasNoErrors()
            ->assertSet('reviewingDelivery', true)
            ->assertSee('-3')                // 47 of the 50 asked
            ->assertSee('258.50')            // 47 × 5.50
            ->assertSee('3 ديسمبر 2026');    // 15 days, the shelter's terms

        $this->assertSame(0, Invoice::count());   // nothing issued while reviewing

        $page->call('deliver');

        $invoice = Invoice::query()->sole();
        $page->assertRedirect(route('invoices.show', $invoice));
        $this->assertSame(InvoiceType::Institution, $invoice->type);
        $this->assertSame('258.50', $invoice->total);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
    }

    public function test_who_took_the_bread_is_typed_while_reviewing(): void
    {
        $order = $this->order();

        $page = Livewire::actingAs($this->cashier)->test(Index::class)
            ->call('startDelivering', $order->id)
            ->call('reviewDelivery')
            ->assertSee('اسم المستلم (اختياري)')
            ->set('recipientName', 'أب')
            ->call('deliver')
            ->assertHasErrors('recipientName')
            ->assertSet('reviewingDelivery', true);   // still there, to correct it

        $this->assertSame(0, Invoice::count());

        $page->set('recipientName', 'أبو محمد')->call('deliver');

        $invoice = Invoice::query()->sole();
        $this->assertSame('أبو محمد', $invoice->recipient_name);
        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $invoice])->assertSee('المستلم')->assertSee('أبو محمد');
        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])->assertSee('استلمه')->assertSee('أبو محمد');

        // The next delivery starts without the last one's name.
        Livewire::actingAs($this->cashier)->test(Index::class)
            ->set('recipientName', 'قديم')
            ->call('startDelivering', $this->order()->id)
            ->assertSet('recipientName', '');
    }

    public function test_an_instant_delivery_takes_who_took_the_bread(): void
    {
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '20')
            ->set('unitPrice', '5.50')
            ->call('reviewNow')
            ->assertSee('اسم المستلم (اختياري)')
            ->set('recipientName', 'ab')
            ->call('deliverNow')
            ->assertHasErrors('recipientName')
            ->assertSet('reviewingNow', true)
            ->set('recipientName', 'أبو محمد')
            ->call('deliverNow');

        $this->assertSame('أبو محمد', Invoice::query()->sole()->recipient_name);
    }

    public function test_the_review_warns_when_the_invoice_will_say_nowhere_to_transfer(): void
    {
        $order = $this->order();
        $warning = 'لا حساب تحويل مسجّل';

        $page = Livewire::actingAs($this->cashier)->test(Index::class)
            ->call('startDelivering', $order->id)
            ->call('reviewDelivery')
            ->assertSee($warning);

        TransferMethod::factory()->create(['account_number' => '1234567']);
        $page->call('backToWeight')->call('reviewDelivery')->assertDontSee($warning);

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '20')
            ->set('unitPrice', '5.50')
            ->call('reviewNow')
            ->assertDontSee($warning);
    }

    public function test_a_wrong_weight_stays_on_the_weighing_with_its_reason(): void
    {
        $order = $this->order();

        Livewire::actingAs($this->cashier)->test(Index::class)
            ->call('startDelivering', $order->id)
            ->set('deliveredKg', '0')
            ->call('reviewDelivery')
            ->assertHasErrors('deliveredKg')
            ->assertSet('reviewingDelivery', false)
            ->call('stopDelivering')
            ->assertSet('deliveringId', null);

        $this->assertSame(0, Invoice::count());
    }

    public function test_an_order_delivered_meanwhile_is_not_delivered_twice(): void
    {
        $order = $this->order();

        $page = Livewire::actingAs($this->cashier)->test(Index::class)
            ->call('startDelivering', $order->id)
            ->call('reviewDelivery');

        app(OrderService::class)->deliver($this->owner, $order, '50', (string) Str::uuid());   // from another screen

        $page->call('deliver')
            ->assertNoRedirect()
            ->assertDispatched('toast')
            ->assertSet('deliveringId', null);

        $this->assertSame(1, Invoice::count());
    }

    public function test_the_production_manager_cannot_deliver(): void
    {
        $order = $this->order();

        Livewire::actingAs($this->baker)->test(Index::class)
            ->assertDontSee('تأكيد التسليم')
            ->call('startDelivering', $order->id)
            ->assertForbidden();
    }

    public function test_the_order_being_delivered_is_set_by_the_server_only(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->cashier)->test(Index::class)->set('deliveringId', $this->order()->id);
    }

    public function test_delivered_orders_link_to_their_invoice(): void
    {
        $order = $this->order();
        $invoice = app(OrderService::class)->deliver($this->cashier, $order, '50', (string) Str::uuid());

        Livewire::actingAs($this->cashier)->test(Index::class, ['show' => 'closed'])
            ->set('show', 'closed')
            ->assertSee(route('invoices.show', $invoice));
    }

    // ---- At once, from the order form ------------------------------------

    public function test_an_institution_taking_its_bread_now_is_delivered_from_the_form(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '5.50')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);

        $page = Livewire::actingAs($this->cashier)->test(Editor::class)
            ->assertSee('تسليم فوري')
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '20')
            ->call('reviewNow')
            ->assertHasNoErrors()
            ->assertSee('لا حساب تحويل مسجّل')
            ->assertSee('110.00')
            ->assertSee('3 ديسمبر 2026');

        $this->assertSame(0, Order::count());

        $page->call('deliverNow');

        $invoice = Invoice::query()->sole();
        $page->assertRedirect(route('invoices.show', $invoice));
        $this->assertSame(OrderStatus::Delivered, Order::query()->sole()->status);
    }

    public function test_an_instant_delivery_says_what_is_missing(): void
    {
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->set('weightKg', '20')
            ->set('unitPrice', '5.50')
            ->call('reviewNow')
            ->assertHasErrors('customer')
            ->assertSet('reviewingNow', false)
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '')
            ->call('reviewNow')
            ->assertHasErrors('weightKg')
            ->call('deliverNow');   // not reviewed: nothing happens

        $this->assertSame([0, 0], [Order::count(), Invoice::count()]);
    }

    // ---- Afterwards -------------------------------------------------------

    public function test_the_delivered_order_shows_what_was_handed_over_and_its_invoice(): void
    {
        $order = $this->order();
        $invoice = app(OrderService::class)->deliver($this->cashier, $order, '47.5', (string) Str::uuid());

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->assertSee('47.5')
            ->assertSee(route('invoices.show', $invoice))
            ->assertSee('سامي');
    }

    public function test_the_invoice_names_its_order_and_cancelling_it_reopens_the_order(): void
    {
        $order = $this->order();
        $invoice = app(OrderService::class)->deliver($this->cashier, $order, '470', (string) Str::uuid());

        Livewire::actingAs($this->owner)->test(Show::class, ['invoice' => $invoice])
            ->assertSee(route('orders.edit', $order))
            ->assertSee('3 ديسمبر 2026')
            ->call('startCancelling')
            ->assertSee('يعود الطلب جاهزاً')
            ->set('reason', 'كُتب الوزن 470 بدل 47')
            ->call('review')
            ->assertSee('«جاهزاً»')
            ->call('cancel')
            ->assertDispatched('toast');

        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);

        // The order, ready again, keeps the cancelled invoice as history.
        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->assertSee('فواتير سابقة أُلغيت')
            ->assertSee('كُتب الوزن 470 بدل 47');
    }

    public function test_the_printed_delivery_invoice_says_when_it_is_due(): void
    {
        $invoice = app(OrderService::class)->deliver($this->cashier, $this->order(), '50', (string) Str::uuid());

        $this->actingAs($this->cashier)->get(route('invoices.print', $invoice))
            ->assertOk()
            ->assertSee('تستحق في')
            ->assertSee('2026-12-03');
    }
}
