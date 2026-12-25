<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\OrderStatus;
use App\Enums\PriceType;
use App\Livewire\Orders\Editor;
use App\Livewire\Orders\Index;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OrderScreensTest extends TestCase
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
        // Monday 16 November, 10:00 in Gaza: the working day began at 04:00.
        $this->travelTo(Carbon::parse('2026-11-16 10:00', 'Asia/Gaza'));

        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل', 'phone' => '0599111222']);
        $this->bread = Product::query()->sole();
    }

    private function order(string $deliverAt = '2026-11-17 07:00', string $weight = '50', array $attributes = []): Order
    {
        return Order::factory()->create([
            'customer_id' => $this->shelter->id,
            'product_id' => $this->bread->id,
            'deliver_at' => Carbon::parse($deliverAt, 'Asia/Gaza'),
            'weight_kg' => $weight,
            'unit_price' => '5.50',
            'created_by' => $this->cashier->id,
            ...$attributes,
        ]);
    }

    // ---- The list ---------------------------------------------------------

    public function test_the_list_is_for_whoever_sees_or_handles_orders(): void
    {
        $this->actingAs($this->baker)->get(route('orders.index'))->assertOk();
        $this->actingAs($this->cashier)->get(route('orders.index'))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Accountant))->get(route('orders.index'))->assertForbidden();
    }

    public function test_open_orders_are_grouped_by_working_day(): void
    {
        $this->order('2026-11-15 07:00', '10');   // yesterday, still open: late
        $this->order('2026-11-16 08:00', '20');   // today, its time passed
        $this->order('2026-11-17 02:00', '30');   // before 04:00 tomorrow: still today's working day
        $this->order('2026-11-17 07:00', '40');   // tomorrow
        $this->order('2026-11-20 07:00', '50');   // later

        Livewire::actingAs($this->cashier)->test(Index::class)
            ->assertSeeInOrder(['متأخرة من أيام سابقة', '10', 'اليوم', '20', '30', 'غداً', '40', 'لاحقاً', '50'])
            ->assertSee('تأخر');
    }

    public function test_each_day_shows_how_many_kilos_to_bake_for_institutions(): void
    {
        $this->order('2026-11-16 08:00', '20.5');
        $this->order('2026-11-16 12:00', '30.25');
        $this->order('2026-11-17 07:00', '40');
        foreach (range(1, 11) as $i) {
            $this->order('2026-11-20 07:00', '1');
        }

        Livewire::actingAs($this->baker)->test(Index::class)
            ->assertSeeInOrder(['اليوم', 'المجموع', '50.75', 'كغ', 'طلبين', 'غداً', 'المجموع', '40', 'طلب واحد', 'لاحقاً', 'المجموع', '11', '11 طلباً']);
    }

    public function test_the_production_manager_sees_what_to_bake_but_no_prices(): void
    {
        $this->order();

        Livewire::actingAs($this->baker)->test(Index::class)
            ->assertSee(['مركز إيواء الأمل', '50', 'بدء التجهيز'])
            ->assertDontSee(['سعر الكيلو', 'الإجمالي التقريبي', 'طلب جديد', 'تعديل']);

        Livewire::actingAs($this->cashier)->test(Index::class)
            ->assertSee(['سعر الكيلو', '275.00', 'طلب جديد', 'تعديل']);
    }

    public function test_an_order_moves_through_the_bakery_from_the_list_and_back(): void
    {
        $order = $this->order();

        $page = Livewire::actingAs($this->baker)->test(Index::class)
            ->call('move', $order->id, OrderStatus::Preparing->value)
            ->assertDispatched('toast')
            ->call('move', $order->id, OrderStatus::Ready->value)
            ->call('move', $order->id, OrderStatus::Preparing->value);

        $this->assertSame(OrderStatus::Preparing, $order->fresh()->status);

        // From the browser anything can come: an unknown status or order does nothing, delivering is not here.
        $page->call('move', $order->id, 'lost')
            ->call('move', 999999, OrderStatus::Ready->value)
            ->call('move', $order->id, OrderStatus::Delivered->value);

        $this->assertSame(OrderStatus::Preparing, $order->fresh()->status);
    }

    public function test_finished_orders_have_their_own_tab(): void
    {
        $order = $this->order();
        app(OrderService::class)->cancel($this->cashier, $order, 'المؤسسة ألغت الطلب');

        Livewire::actingAs($this->cashier)->test(Index::class)
            ->assertSee('لا طلبات مفتوحة')
            ->set('show', 'closed')
            ->assertSee(['مركز إيواء الأمل', 'ملغى', 'المؤسسة ألغت الطلب']);
    }

    // ---- The form ----------------------------------------------------------

    public function test_only_whoever_handles_institution_invoices_opens_the_form(): void
    {
        $this->actingAs($this->cashier)->get(route('orders.create'))->assertOk();
        $this->actingAs($this->baker)->get(route('orders.create'))->assertForbidden();
        $this->actingAs($this->baker)->get(route('orders.edit', $this->order()))->assertForbidden();
    }

    public function test_a_new_order_finds_only_institutions_starts_from_the_selling_price_and_is_saved(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Customer::factory()->create(['name' => 'مركز فرد', 'phone' => '0599000111']);   // an individual: never offered

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->assertSet('unitPrice', '6.00')
            ->assertSet('deliverAt', '2026-11-17T07:00')
            ->set('customerSearch', 'مركز')
            ->assertSee('مركز إيواء الأمل')
            ->assertDontSee('مركز فرد')
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '٤٠')
            ->set('unitPrice', '5.5')
            ->assertSee('220.00')   // the estimate while typing
            ->set('notes', 'يُسلَّم عند البوابة')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('orders.index'));

        $order = Order::query()->sole();
        $this->assertTrue($order->customer->is($this->shelter));
        $this->assertSame('40.000', $order->weight_kg);
        $this->assertSame('5.50', $order->unit_price);
    }

    public function test_a_new_order_is_taken_like_the_previous_one_in_one_tap(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        $orders = app(OrderService::class);
        $orders->deliver($this->cashier, $this->order('2026-11-14 06:30', '120', ['notes' => 'عند البوابة']), '118', (string) Str::uuid());
        $orders->cancel($this->cashier, $this->order('2026-11-15 07:00', '999'), 'كُتب خطأ');   // cancelled: never the one copied

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->assertDontSee('مثل الطلب السابق')   // no institution yet
            ->call('chooseCustomer', $this->shelter->id)
            ->assertSee(['آخر طلب', '120', 'السبت 14 نوفمبر', '06:30', 'مثل الطلب السابق'])
            ->assertSee('سعر البيع الآن')       // agreed at 5.50, selling at 6.00 now
            ->assertDontSee('999')
            ->call('copyPrevious')
            ->assertSet('deliverAt', '2026-11-17T06:30')   // the day chosen, at its usual hour
            ->assertSet('weightKg', '120')
            ->assertSet('unitPrice', '5.50')
            ->assertSet('notes', 'عند البوابة')
            ->call('save')
            ->assertHasNoErrors();

        // Copying tomorrow's order takes the day after, not the same day twice.
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->assertSee('الثلاثاء 17 نوفمبر')
            ->call('copyPrevious')
            ->assertSet('deliverAt', '2026-11-18T06:30')
            ->assertDontSee('لها في هذا اليوم');

        $this->assertSame(3, Order::count());
    }

    public function test_only_a_new_order_with_an_institution_that_ordered_before_copies(): void
    {
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->assertDontSee('مثل الطلب السابق')
            ->call('copyPrevious')
            ->assertSet('weightKg', '');

        $order = $this->order('2026-11-17 07:00', '50');
        $this->order('2026-11-20 07:00', '80');

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->assertDontSee('مثل الطلب السابق')
            ->call('copyPrevious')
            ->assertSet('weightKg', '50');   // an order being changed stays as it is
    }

    public function test_the_form_points_out_another_open_order_on_the_same_working_day(): void
    {
        $orders = app(OrderService::class);
        $morning = $this->order('2026-11-17 07:00', '50');
        $night = $this->order('2026-11-18 02:00', '30');   // before 04:00: still the 17th's working day
        $delivered = $this->order('2026-11-17 09:00', '20');
        $orders->deliver($this->cashier, $delivered, '20', (string) Str::uuid());
        $cancelled = $this->order('2026-11-17 10:00', '10');
        $orders->cancel($this->cashier, $cancelled, 'ألغته المؤسسة');

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)   // the form starts on the 17th
            ->assertSee('لها في هذا اليوم طلبان مفتوحان آخران')
            ->assertSee([route('orders.edit', $morning), route('orders.edit', $night)])
            ->assertDontSee(route('orders.edit', $delivered))
            ->assertDontSee(route('orders.edit', $cancelled))
            ->set('deliverAt', '2026-11-19T07:00')
            ->assertDontSee('لها في هذا اليوم')
            ->set('deliverAt', 'غير صالح')
            ->assertDontSee('لها في هذا اليوم');

        // Changing an order: the others of its day, never itself.
        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $morning])
            ->assertSee('لها في هذا اليوم طلب مفتوح آخر')
            ->assertSee(route('orders.edit', $night))
            ->assertDontSee(route('orders.edit', $morning));
    }

    public function test_the_form_says_what_is_missing_under_its_field(): void
    {
        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('save')
            ->assertHasErrors('customer')
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '0')
            ->set('unitPrice', '5')
            ->call('save')
            ->assertHasErrors('weightKg')
            ->set('weightKg', '50')
            ->set('deliverAt', '2026-11-15T07:00')
            ->call('save')
            ->assertHasErrors('deliverAt');

        $this->assertSame(0, Order::count());
    }

    public function test_choosing_an_institution_shows_what_it_owes_and_what_is_overdue(): void
    {
        Invoice::factory()->forInstitution($this->shelter)->create(['total' => '300.00', 'subtotal' => '300.00', 'due_date' => today()->subDays(5)]);
        Invoice::factory()->forInstitution($this->shelter)->create(['total' => '200.00', 'subtotal' => '200.00', 'paid' => '50.00', 'status' => 'partially_paid', 'due_date' => today()->addDays(10)]);

        $debt = app(OrderService::class)->institutionDebt($this->shelter);
        $this->assertSame(['owed' => '450.00', 'overdue' => '300.00', 'overdue_invoices' => 1], $debt);

        Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->assertSee(['عليها الآن', '450.00', 'منها متأخر', '300.00']);
    }

    public function test_an_open_order_is_changed_but_its_institution_stays(): void
    {
        $order = $this->order();
        $other = Customer::factory()->institution()->create();

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->assertSet('weightKg', '50')
            ->call('chooseCustomer', $other->id)
            ->assertSet('customerId', $this->shelter->id)
            ->set('weightKg', '65')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('65.000', $order->fresh()->weight_kg);
        $this->assertTrue($order->fresh()->customer->is($this->shelter));
    }

    public function test_an_order_is_cancelled_from_its_form_with_a_reason(): void
    {
        $order = $this->order();

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->set('cancelReason', 'لا')
            ->call('cancel')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'المؤسسة ألغت الطلب بالهاتف')
            ->call('cancel')
            ->assertRedirect(route('orders.index'));

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_a_cancelled_order_opens_read_only(): void
    {
        $order = $this->order();
        app(OrderService::class)->cancel($this->cashier, $order, 'المؤسسة ألغت الطلب');

        Livewire::actingAs($this->cashier)->test(Editor::class, ['order' => $order])
            ->assertSee(['ملغى', 'المؤسسة ألغت الطلب', 'فلا يتغير'])
            ->assertDontSee('حفظ التعديل');
    }

    public function test_a_new_order_sent_twice_is_one_order(): void
    {
        $page = Livewire::actingAs($this->cashier)->test(Editor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->set('weightKg', '50')
            ->set('unitPrice', '5');

        app(OrderService::class)->create($this->cashier, $this->shelter, $this->bread, '2026-11-17 07:00', '50', '5', '', $page->get('requestToken'));
        $page->call('save')->assertHasNoErrors();

        $this->assertSame(1, Order::count());
        $this->assertTrue(Str::isUuid($page->get('requestToken')));
    }
}
