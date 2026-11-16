<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\OrderStatus;
use App\Enums\PriceType;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PriceService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class OrderServiceTest extends TestCase
{
    use RefreshDatabase;

    private OrderService $orders;

    private User $cashier;

    private Customer $shelter;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        // Monday 16 November, 10:00 in Gaza: the working day began at 04:00.
        $this->travelTo(Carbon::parse('2026-11-16 10:00', 'Asia/Gaza'));

        $this->orders = app(OrderService::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل']);
        $this->bread = Product::query()->sole();
    }

    private function take(array $changes = [], ?User $by = null): Order
    {
        $terms = [...['deliver_at' => '2026-11-17T07:00', 'weight_kg' => '50', 'unit_price' => '5', 'notes' => ''], ...$changes];

        return $this->orders->create(
            $by ?? $this->cashier,
            $changes['institution'] ?? $this->shelter,
            $this->bread,
            $terms['deliver_at'],
            $terms['weight_kg'],
            $terms['unit_price'],
            $terms['notes'],
            $changes['token'] ?? (string) Str::uuid(),
        );
    }

    public function test_a_cashier_takes_an_order_and_it_is_logged(): void
    {
        $order = $this->take(['weight_kg' => '٧٥٫٥', 'unit_price' => '4.5', 'notes' => '  يوصل قبل الثامنة  ']);

        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame('75.500', $order->fresh()->weight_kg);
        $this->assertSame('4.50', $order->fresh()->unit_price);
        $this->assertSame('يوصل قبل الثامنة', $order->notes);
        $this->assertSame('2026-11-17 07:00', $order->fresh()->deliver_at->format('Y-m-d H:i'));
        $this->assertSame('339.75', $order->fresh()->estimatedTotal());

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::OrderCreated->value)->sole());
        $this->assertSame('سامي', $entry->actorName());
        $this->assertSame('طلب #'.$order->id.' لـمركز إيواء الأمل', $entry->subjectName());
        $this->assertContains('17 نوفمبر 2026، 07:00', array_column($entry->changes(), 'new'));
    }

    public function test_the_same_request_twice_takes_one_order_and_a_token_belongs_to_its_sender(): void
    {
        $token = (string) Str::uuid();

        $first = $this->take(['token' => $token]);
        $second = $this->take(['token' => $token, 'weight_kg' => '80']);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, Order::count());

        $this->expectException(ValidationException::class);
        $this->take(['token' => $token], User::factory()->create()->assignRole(DefaultRole::Cashier));
    }

    public function test_only_an_active_institution_orders(): void
    {
        foreach ([Customer::factory()->create(), Customer::factory()->institution()->archived()->create()] as $customer) {
            try {
                $this->take(['institution' => $customer]);
                $this->fail('An individual or an archived institution must not order.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('customer', $exception->errors());
            }
        }

        $this->assertSame(0, Order::count());
    }

    public function test_the_delivery_time_is_from_this_working_day_to_a_year_ahead(): void
    {
        $this->assertNotNull($this->take(['deliver_at' => '2026-11-16 05:30']));   // earlier today, after 04:00

        foreach (['2026-11-16 03:30', '2026-11-15 12:00', '2027-11-17 07:00', '2026-02-30 07:00', '17/11/2026', ''] as $time) {
            try {
                $this->take(['deliver_at' => $time]);
                $this->fail("{$time} must be refused.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('deliver_at', $exception->errors());
            }
        }
    }

    public function test_weight_and_price_must_be_real_amounts(): void
    {
        foreach ([['weight_kg' => '0'], ['weight_kg' => '10000'], ['weight_kg' => '1.2345'], ['unit_price' => '0'], ['unit_price' => '4.555'], ['unit_price' => 'abc']] as $bad) {
            try {
                $this->take($bad);
                $this->fail(json_encode($bad).' must be refused.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(array_key_first($bad), $exception->errors());
            }
        }
    }

    public function test_the_price_is_suggested_from_the_current_selling_price(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        app(PriceService::class)->set(PriceType::BreadPerKg, $this->bread, '6.00', null, null, $owner);

        $this->assertSame('6.00', $this->orders->suggestedPrice($this->bread));
    }

    public function test_an_edit_logs_only_what_changed_before_and_after(): void
    {
        $order = $this->take();

        $this->orders->update($this->cashier, $order, '2026-11-17T07:00', '60', '5', '');
        $this->orders->update($this->cashier, $order, '2026-11-17T07:00', '60', '5.00', '');   // nothing new

        $edits = Activity::query()->where('description', ActivityDescription::OrderUpdated->value)->get();
        $this->assertCount(1, $edits);
        $this->assertSame(['weight_kg' => '50.000'], $edits->sole()->attribute_changes->get('old'));
        $this->assertSame('60.000', $order->fresh()->weight_kg);
    }

    public function test_the_production_manager_moves_an_order_through_the_bakery_either_way(): void
    {
        $order = $this->take();
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        $this->orders->moveTo($baker, $order, OrderStatus::Preparing);
        $this->orders->moveTo($baker, $order, OrderStatus::Ready);
        $this->orders->moveTo($baker, $order, OrderStatus::Ready);   // pressed twice
        $this->orders->moveTo($baker, $order, OrderStatus::Preparing);   // a mistake taken back

        $this->assertSame(OrderStatus::Preparing, $order->fresh()->status);
        $this->assertSame(3, Activity::query()->where('description', ActivityDescription::OrderStatusChanged->value)->count());

        $this->orders->moveTo($this->cashier, $order, OrderStatus::Ready);   // the cashier may too
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);

        foreach ([OrderStatus::Delivered, OrderStatus::Cancelled] as $final) {
            try {
                $this->orders->moveTo($baker, $order, $final);
                $this->fail('Delivering and cancelling have their own steps.');
            } catch (ValidationException) {
                $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->orders->moveTo(User::factory()->create()->assignRole(DefaultRole::Accountant), $order, OrderStatus::New);
    }

    public function test_the_production_manager_neither_takes_nor_changes_nor_cancels_an_order(): void
    {
        $order = $this->take();
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        foreach ([
            fn () => $this->take([], $baker),
            fn () => $this->orders->update($baker, $order, '2026-11-17T07:00', '60', '5', ''),
            fn () => $this->orders->cancel($baker, $order, 'المؤسسة ألغت الطلب'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Only whoever handles institution invoices may do this.');
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_a_cancelled_order_keeps_why_and_never_changes_again(): void
    {
        $order = $this->take();

        try {
            $this->orders->cancel($this->cashier, $order, 'لا');
            $this->fail('A reason is needed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->orders->cancel($this->cashier, $order, 'المؤسسة ألغت الطلب بالهاتف');

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('المؤسسة ألغت الطلب بالهاتف', $order->cancelled_reason);
        $this->assertSame(1, Activity::query()->where('description', ActivityDescription::OrderCancelled->value)->count());

        foreach ([
            fn () => $this->orders->update($this->cashier, $order, '2026-11-17T07:00', '60', '5', ''),
            fn () => $this->orders->moveTo($this->cashier, $order, OrderStatus::Preparing),
            fn () => $this->orders->cancel($this->cashier, $order, 'مرة ثانية للتجربة'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A cancelled order is final.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors());
            }
        }
    }

    public function test_the_model_refuses_what_the_service_never_does(): void
    {
        $order = $this->take();

        $this->assertThrows(fn () => $order->update(['customer_id' => Customer::factory()->institution()->create()->id]), LogicException::class);
        $this->assertThrows(fn () => $order->delete(), LogicException::class);

        $this->orders->cancel($this->cashier, $order, 'المؤسسة ألغت الطلب');
        $this->assertThrows(fn () => $order->fresh()->update(['notes' => 'بعد الإلغاء']), LogicException::class);
    }

    public function test_the_database_guards_orders_even_from_outside_the_application(): void
    {
        $order = $this->take();
        $other = Customer::factory()->institution()->create();
        $rows = fn () => DB::table('orders')->where('id', $order->id);

        $refused = [
            'delete' => fn () => $rows()->delete(),
            'another institution' => fn () => $rows()->update(['customer_id' => $other->id]),
            'another creator' => fn () => $rows()->update(['created_by' => User::factory()->create()->id]),
            'no weight' => fn () => $rows()->update(['weight_kg' => 0]),
            'free bread' => fn () => $rows()->update(['unit_price' => 0]),
            'unknown status' => fn () => $rows()->update(['status' => 'lost']),
            'delivered without invoice' => fn () => $rows()->update(['status' => 'delivered', 'delivered_at' => now(), 'delivered_by' => $this->cashier->id]),
            'cancelled without reason' => fn () => $rows()->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->cashier->id]),
        ];

        foreach ($refused as $what => $attempt) {
            try {
                $attempt();
                $this->fail("The database let through: {$what}.");
            } catch (QueryException) {
                $this->assertDatabaseHas('orders', ['id' => $order->id, 'customer_id' => $this->shelter->id, 'status' => 'new']);
            }
        }

        // Once delivered (6.3 does this through the service), it is frozen.
        $invoice = Invoice::factory()->create();
        $rows()->update(['status' => 'delivered', 'invoice_id' => $invoice->id, 'delivered_at' => now(), 'delivered_by' => $this->cashier->id]);

        $this->expectException(QueryException::class);
        $rows()->update(['notes' => 'تعديل بعد التسليم']);
    }
}
