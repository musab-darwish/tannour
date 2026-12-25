<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Services\ProductCountService;
use App\Services\SaleService;
use App\Support\ActivityEntry;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Delivering an institution's order: the invoice it issues, what happens
 * if that invoice is cancelled, and the bread it takes off the daily count.
 */
class OrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private OrderService $orders;

    private User $owner;

    private User $cashier;

    private Customer $school;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Asia/Gaza'));

        $this->orders = app(OrderService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء', 'payment_terms_days' => 15]);
        $this->bread = Product::query()->sole();
    }

    private function order(string $weight = '50', string $price = '5.55'): Order
    {
        return $this->orders->create($this->cashier, $this->school, $this->bread, '2026-11-19 07:00', $weight, $price, '', (string) Str::uuid());
    }

    private function deliver(Order $order, string $weight, ?string $token = null, ?User $by = null): Invoice
    {
        return $this->orders->deliver($by ?? $this->cashier, $order, $weight, $token ?? (string) Str::uuid());
    }

    public function test_delivering_issues_the_institution_invoice_from_the_weight_handed_over(): void
    {
        $order = $this->order();

        $invoice = $this->deliver($order, '٤٧٫٣');   // less than asked, typed on an Arabic keyboard

        // 47.3 × 5.55 = 262.515 → 262.52 on the line, and 262.50 after rounding to 0.10.
        $this->assertSame(InvoiceType::Institution, $invoice->type);
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->status);
        $this->assertTrue($invoice->customer->is($this->school));
        $this->assertTrue($invoice->order->is($order));
        $this->assertSame(['262.52', '-0.02', '262.50', '0.00'], [$invoice->subtotal, $invoice->rounding, $invoice->total, $invoice->paid]);
        $this->assertSame('2026-12-03', $invoice->due_date->toDateString());   // 15 days, the school's terms
        $this->assertNull($invoice->shift_id);

        $line = $invoice->items()->sole();
        $this->assertSame(['47.300', '5.55', '262.52'], [$line->quantity, $line->unit_price, $line->total]);
        $this->assertTrue($line->product->is($this->bread));

        $order->refresh();
        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertSame($invoice->id, $order->invoice_id);
        $this->assertSame('50.000', $order->weight_kg);   // what was asked stays

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::OrderDelivered->value)->sole());
        $this->assertSame('سامي', $entry->actorName());
        $this->assertContains('47.3 كغ', array_column($entry->changes(), 'new'));
        $this->assertContains('3 ديسمبر 2026', array_column($entry->changes(), 'new'));
    }

    public function test_the_invoice_keeps_where_to_pay_by_transfer_as_it_was_when_issued(): void
    {
        $bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين', 'account_holder' => 'مخبز تنّور', 'account_number' => '1234567']);
        TransferMethod::factory()->create(['name' => 'PalPay', 'account_number' => '0599000111']);
        TransferMethod::factory()->create(['name' => 'جوال باي']);                                          // no number: nowhere to send
        TransferMethod::factory()->inactive()->create(['name' => 'بنك قديم', 'account_number' => '999']);   // stopped

        $invoice = $this->deliver($this->order(), '50');
        $bank->update(['account_number' => '7654321']);   // changed after the invoice was given

        $this->assertSame([
            ['name' => 'PalPay', 'holder' => null, 'number' => '0599000111'],
            ['name' => 'بنك فلسطين', 'holder' => 'مخبز تنّور', 'number' => '1234567'],
        ], $invoice->fresh()->issuer['transfer_accounts']);

        $this->actingAs($this->cashier)->get(route('invoices.print', $invoice))
            ->assertOk()
            ->assertSee('للدفع بالتحويل')
            ->assertSee('1234567')
            ->assertDontSee('7654321')
            ->assertSee('باسم مخبز تنّور')
            ->assertDontSee('999');

        $this->get(route('invoices.show', $invoice))->assertSee('0599000111');
    }

    public function test_a_paid_or_cancelled_invoice_asks_nobody_to_transfer(): void
    {
        TransferMethod::factory()->create(['account_number' => '1234567']);
        $invoice = $this->deliver($this->order(), '50');
        $this->assertCount(1, $invoice->accountsToPayInto());

        $paid = (clone $invoice)->forceFill(['paid' => $invoice->total]);
        $cancelled = (clone $invoice)->forceFill(['status' => InvoiceStatus::Cancelled]);
        $this->assertSame([], $paid->accountsToPayInto());
        $this->assertSame([], $cancelled->accountsToPayInto());

        $this->actingAs($this->cashier);
        $this->view('invoices.print', ['invoice' => $invoice, 'copyNumber' => 0, 'hasLogo' => false])->assertSee('للدفع بالتحويل');
        $this->view('invoices.print', ['invoice' => $paid, 'copyNumber' => 0, 'hasLogo' => false])->assertDontSee('للدفع بالتحويل');
    }

    public function test_a_reprinted_invoice_says_what_was_paid_and_what_is_left(): void
    {
        $invoice = $this->deliver($this->order(), '50');
        $this->actingAs($this->cashier);
        $print = fn (Invoice $invoice) => $this->view('invoices.print', ['invoice' => $invoice, 'copyNumber' => 0, 'hasLogo' => false]);

        // Nothing paid yet: the total is what is owed, no extra lines.
        $print($invoice)->assertDontSee('المدفوع حتى الطباعة')->assertDontSee('المتبقي');

        $part = (clone $invoice)->forceFill(['paid' => '100.00']);
        $print($part)
            ->assertSeeInOrder(['الإجمالي', 'المدفوع حتى الطباعة', '100.00 شيكل', 'المتبقي', Money::format($part->balance()).' شيكل']);

        $paid = (clone $invoice)->forceFill(['paid' => $invoice->total]);
        $print($paid)->assertSee('مدفوعة بالكامل')->assertDontSee('المتبقي');

        // A cancelled invoice is owed by nobody.
        $cancelled = (clone $part)->forceFill(['status' => InvoiceStatus::Cancelled]);
        $print($cancelled)->assertDontSee('المتبقي');
    }

    public function test_the_reprint_lists_each_payment_that_arrived(): void
    {
        $bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        Shift::factory()->for($this->cashier)->create();
        $invoice = $this->deliver($this->order(), '50');   // 277.50
        $payments = app(InstitutionPaymentService::class);
        $payments->receive($this->cashier, $this->school, '100', PaymentMethod::Cash, null, null, $invoice->id, (string) Str::uuid());
        $payments->receive($this->owner, $this->school, '50', PaymentMethod::Transfer, $bank, 'TX7001', $invoice->id, (string) Str::uuid());
        $payments->receive($this->cashier, $this->school, '20', PaymentMethod::Transfer, $bank, 'TX7002', $invoice->id, (string) Str::uuid());   // waiting

        $this->actingAs($this->cashier)->get(route('invoices.print', $invoice))
            ->assertSeeInOrder(['الدفعات حتى الطباعة', 'نقدي', '100.00 شيكل', 'تحويل — بنك فلسطين', 'TX7001', '50.00 شيكل', 'المدفوع حتى الطباعة', '150.00 شيكل', 'المتبقي', '127.50 شيكل'])
            ->assertDontSee('TX7002')
            ->assertDontSee('<span>الدفع</span>', false);
    }

    public function test_an_invoice_paid_at_the_counter_lists_no_accounts(): void
    {
        TransferMethod::factory()->create(['account_number' => '1234567']);
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();

        $sale = app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), '2', PaymentMethod::Cash);

        $this->assertArrayNotHasKey('transfer_accounts', $sale->issuer);
        $this->actingAs($this->cashier)->get(route('invoices.print', $sale))->assertDontSee('للدفع بالتحويل');
    }

    public function test_the_invoice_takes_the_next_number_of_the_one_series(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();
        $sale = app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), '2', PaymentMethod::Cash);

        $invoice = $this->deliver($this->order(), '50');

        $this->assertSame($sale->number + 1, $invoice->number);
    }

    public function test_an_order_is_delivered_from_any_open_status(): void
    {
        $new = $this->order();
        $preparing = $this->order();
        $this->orders->moveTo($this->cashier, $preparing, OrderStatus::Preparing);

        $this->deliver($new, '50');
        $this->deliver($preparing, '50');

        $this->assertSame(2, Order::query()->where('status', OrderStatus::Delivered)->count());
    }

    public function test_the_delivery_invoice_opens_and_prints_without_a_shift(): void
    {
        $invoice = $this->deliver($this->order(), '47.3');

        $this->actingAs($this->cashier)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('مدرسة الشهداء')
            ->assertSee('47.3');

        $this->get(route('invoices.print', $invoice))->assertOk()->assertSee('262.50');
    }

    public function test_a_delivery_needs_a_real_weight_and_happens_once(): void
    {
        $order = $this->order(price: '5');

        foreach (['0', '-1', 'abc', '10000'] as $bad) {
            $this->assertThrows(fn () => $this->deliver($order, $bad), ValidationException::class);
        }

        // 0.001 kg × 5.00 is 0.01, which rounds to nothing.
        $this->assertThrows(fn () => $this->deliver($order, '0.001'), ValidationException::class);
        $this->assertSame(0, Invoice::count());

        $token = (string) Str::uuid();
        $first = $this->deliver($order, '50', $token);
        $again = $this->deliver($order->fresh(), '50', $token);   // the same request, twice

        $this->assertTrue($first->is($again));
        $this->assertSame(1, Invoice::count());

        try {
            $this->deliver($order->fresh(), '50');
            $this->fail('A delivered order was delivered again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_a_delivery_token_belongs_to_its_sender_and_its_order(): void
    {
        $order = $this->order();
        $token = (string) Str::uuid();
        $this->deliver($order, '50', $token);
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->assertThrows(fn () => $this->deliver($order->fresh(), '50', $token, $colleague), ValidationException::class);
        $this->assertThrows(fn () => $this->deliver($this->order(), '50', $token), ValidationException::class);
    }

    public function test_only_whoever_handles_institution_invoices_delivers(): void
    {
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        $this->expectException(AuthorizationException::class);
        $this->deliver($this->order(), '50', by: $baker);
    }

    public function test_cancelling_the_invoice_sends_the_order_back_to_ready_for_the_right_weight(): void
    {
        $order = $this->order();
        $wrong = $this->deliver($order, '470');   // 47 typed as 470

        app(CancellationService::class)->cancel($wrong, $this->owner, 'كُتب الوزن 470 بدل 47');

        $order->refresh();
        $this->assertSame(OrderStatus::Ready, $order->status);
        $this->assertNull($order->invoice_id);
        $this->assertNull($order->delivered_at);
        $this->assertTrue($wrong->fresh()->order->is($order));   // the cancelled invoice keeps its link
        $this->assertSame(1, Activity::query()->where('description', ActivityDescription::OrderReopened->value)->count());

        $right = $this->deliver($order, '47');

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertSame($right->id, $order->fresh()->invoice_id);
        $this->assertSame([$wrong->id, $right->id], $order->invoices()->orderBy('id')->pluck('id')->all());
    }

    public function test_the_database_keeps_a_delivered_order_and_its_invoice_link(): void
    {
        $order = $this->order();
        $invoice = $this->deliver($order, '50');
        $rows = fn () => DB::table('orders')->where('id', $order->id);

        $refused = [
            'back to ready while its invoice stands' => fn () => $rows()->update(['status' => 'ready', 'invoice_id' => null, 'delivered_at' => null, 'delivered_by' => null]),
            'a new weight after delivery' => fn () => $rows()->update(['weight_kg' => 60]),
            'an invoice moved to another order' => fn () => DB::table('invoices')->where('id', $invoice->id)->update(['order_id' => $this->order()->id]),
            'an order on a direct sale invoice' => fn () => DB::table('invoices')->where('id', Invoice::factory()->create()->id)->update(['order_id' => $order->id]),
        ];

        foreach ($refused as $what => $attempt) {
            try {
                $attempt();
                $this->fail("The database let through: {$what}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Once its invoice is cancelled, it may go back to ready, and only that.
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'وزن خطأ']);
        $this->assertThrows(fn () => $rows()->update(['status' => 'ready', 'invoice_id' => null, 'delivered_at' => null, 'delivered_by' => null, 'weight_kg' => 60]), QueryException::class);

        $rows()->update(['status' => 'ready', 'invoice_id' => null, 'delivered_at' => null, 'delivered_by' => null]);
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
    }

    public function test_who_took_the_bread_goes_on_the_invoice_when_known(): void
    {
        $taken = $this->orders->deliver($this->cashier, $this->order(), '50', (string) Str::uuid(), "  أبو   محمد\n");
        $byDriver = $this->deliver($this->order(), '50');

        $this->assertSame('أبو محمد', $taken->recipient_name);
        $this->assertNull($byDriver->recipient_name);
        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::OrderDelivered->value)->where('subject_id', $taken->order_id)->sole());
        $this->assertSame('أبو محمد', array_column($entry->changes(), 'new', 'label')['المستلم']);

        // Printed for signing; the driver's has a line for the name, to write by hand.
        $this->actingAs($this->cashier)->get(route('invoices.print', $taken))
            ->assertSeeInOrder(['استلام الخبز', 'الاسم', 'أبو محمد', 'التوقيع']);
        $this->actingAs($this->cashier)->get(route('invoices.print', $byDriver))
            ->assertSeeInOrder(['استلام الخبز', 'الاسم', 'التوقيع']);

        foreach (['ab', str_repeat('أ', 121)] as $name) {
            $this->assertThrows(fn () => $this->orders->deliver($this->cashier, $this->order(), '50', (string) Str::uuid(), $name), ValidationException::class, 'اسم المستلم');
        }
        $this->assertThrows(fn () => $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '20', '5.55', '', (string) Str::uuid(), 'ab'), ValidationException::class);
        $this->assertSame(2, Invoice::count());   // nothing issued, no order taken, for a name refused
        $this->assertSame(4, Order::count());

        $now = $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '20', '5.55', '', (string) Str::uuid(), 'الأستاذة سعاد');
        $this->assertSame('الأستاذة سعاد', $now->recipient_name);

        // Fixed once issued, and only ever on an institution's invoice.
        $this->assertThrows(fn () => DB::table('invoices')->where('id', $taken->id)->update(['recipient_name' => 'غيره']), QueryException::class);
        $this->assertThrows(fn () => DB::table('invoices')->where('id', $byDriver->id)->update(['recipient_name' => 'غيره']), QueryException::class);
        $this->assertThrows(fn () => Invoice::factory()->create(['recipient_name' => 'أحد']), QueryException::class);
    }

    public function test_a_cancelled_institution_invoice_asks_nobody_to_sign(): void
    {
        $invoice = $this->deliver($this->order(), '50');
        app(CancellationService::class)->cancel($invoice, $this->owner, 'وزن خطأ');

        $this->actingAs($this->owner)->get(route('invoices.print', $invoice))->assertDontSee('استلام الخبز');
    }

    public function test_an_institution_taking_its_bread_now_gets_its_order_and_invoice_at_once(): void
    {
        $token = (string) Str::uuid();

        $invoice = $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '٢٠', '5.55', 'أخذها المدير بنفسه', $token);
        $again = $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '20', '5.55', '', $token);   // a double tap

        $this->assertTrue($invoice->is($again));
        $order = Order::query()->sole();
        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertSame($invoice->id, $order->invoice_id);
        $this->assertSame(['20.000', '5.55', 'أخذها المدير بنفسه'], [$order->weight_kg, $order->unit_price, $order->notes]);
        $this->assertSame('2026-11-18 10:00', $order->deliver_at->format('Y-m-d H:i'));
        $this->assertSame('111.00', $invoice->total);

        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->assertThrows(fn () => $this->orders->deliverNow($colleague, $this->school, $this->bread, '20', '5.55', '', $token), ValidationException::class);
    }

    public function test_an_instant_delivery_refused_leaves_no_order_behind(): void
    {
        $this->assertThrows(fn () => $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '0.001', '5', '', (string) Str::uuid()), ValidationException::class);
        $this->assertThrows(fn () => $this->orders->deliverNow($this->cashier, $this->school, $this->bread, '20', '0', '', (string) Str::uuid()), ValidationException::class);

        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->assertThrows(fn () => $this->orders->deliverNow($baker, $this->school, $this->bread, '20', '5', '', (string) Str::uuid()), AuthorizationException::class);

        $this->assertSame([0, 0], [Order::count(), Invoice::count()]);
    }

    public function test_the_review_shows_what_the_invoice_will_say(): void
    {
        $this->assertSame(['weight' => '47.300', 'subtotal' => '262.52', 'total' => '262.50'], $this->orders->deliveryFigures('47.3', '5.55'));

        $this->assertThrows(fn () => $this->orders->deliveryFigures('0.001', '5'), ValidationException::class);
        $this->assertThrows(fn () => $this->orders->deliveryFigures('5', 'abc'), ValidationException::class);
    }

    public function test_the_daily_count_takes_institution_bread_off_as_delivered_not_sold(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $counts = app(ProductCountService::class);
        $counts->record($monitor, $this->bread, '100', '', '', (string) Str::uuid());   // the opening count

        $this->travel(1)->hours();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Shift::factory()->for($this->cashier)->create();
        app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), '2', PaymentMethod::Cash);
        $this->deliver($this->order(), '47.3');
        $cancelled = $this->deliver($this->order(), '10');
        app(CancellationService::class)->cancel($cancelled, $this->owner, 'كُتب الوزن خطأ');

        $preview = $counts->preview($this->bread);

        $this->assertSame('2.000', $preview['sold']);
        $this->assertSame('47.300', $preview['delivered']);
    }
}
