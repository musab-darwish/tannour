<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\CustomerType;
use App\Enums\DefaultRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Livewire\Customers\Editor as CustomerEditor;
use App\Livewire\Orders\Editor as OrderEditor;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CustomerService;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Support\ActivityEntry;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An institution's debt limit: what it owes with its open orders, less
 * the money it paid ahead, may not pass it when an order is taken.
 */
class CreditLimitTest extends TestCase
{
    use RefreshDatabase;

    private OrderService $orders;

    private User $owner;

    private User $cashier;

    private Customer $shelter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        // Monday 16 November, 10:00 in Gaza.
        $this->travelTo(Carbon::parse('2026-11-16 10:00', 'Asia/Gaza'));

        $this->orders = app(OrderService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        $this->shelter = Customer::factory()->institution()->create(['name' => 'مركز إيواء الأمل', 'credit_limit' => '1000']);
    }

    /** An order of $kilos × 5.00 for the shelter. */
    private function take(string $kilos, ?Customer $institution = null): Order
    {
        return $this->orders->create($this->cashier, $institution ?? $this->shelter, Product::query()->sole(), '2026-11-17 07:00', $kilos, '5', '', (string) Str::uuid());
    }

    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            return $exception->errors()['credit_limit'][0] ?? throw $exception;
        }

        $this->fail('The order was taken past the debt limit.');
    }

    // ---- What counts towards the limit ------------------------------------------

    public function test_what_it_owes_its_open_orders_and_its_credit_all_count_and_a_pending_transfer_does_not(): void
    {
        $this->orders->deliver($this->cashier, $this->take('50'), '50', (string) Str::uuid());   // owes 250
        $open = $this->take('60');                                                                // 300 open
        $this->assertSame('550.00', $this->orders->creditUse($this->shelter)['used']);

        app(InstitutionPaymentService::class)->receive($this->cashier, $this->shelter, '100', PaymentMethod::Cash, null, null, null, (string) Str::uuid());
        $this->orders->receiveAdvance($this->cashier, $open, '50', PaymentMethod::Cash, null, null, (string) Str::uuid());
        // A transfer the cashier records waits for the accountant: it does not count yet.
        app(InstitutionPaymentService::class)->receive($this->cashier, $this->shelter, '500', PaymentMethod::Transfer, TransferMethod::factory()->create(), 'TX1001', null, (string) Str::uuid());

        $this->assertSame(['limit' => '1000.00', 'used' => '400.00', 'room' => '600.00'], $this->orders->creditUse($this->shelter->fresh()));

        // Up to the limit itself is fine; a shekel past it is not.
        $this->take('120');
        $this->assertSame(
            'بلغت مركز إيواء الأمل حد دينها ('.Money::display('1000.00').'): عليها مع طلباتها المفتوحة '.Money::display('1000.00').'. اطلب منها دفعة قبل طلب جديد.',
            $this->refusal(fn () => $this->take('0.2')),
        );
        $this->assertSame(3, Order::query()->count());
    }

    public function test_a_refused_order_says_how_much_room_is_left(): void
    {
        $this->take('150');   // 750 of 1000

        $this->assertSame(
            'حد دين مركز إيواء الأمل '.Money::display('1000.00').'، وعليها مع طلباتها المفتوحة '.Money::display('750.00').'، فلا يتسع إلا لطلب بـ '.Money::display('250.00').'. خفّف الطلب، أو اطلب منها دفعة.',
            $this->refusal(fn () => $this->take('51')),
        );

        $this->take('50');
        $this->assertSame('0.00', $this->orders->creditUse($this->shelter)['room']);
    }

    public function test_a_cancelled_or_delivered_order_counts_only_once_and_credit_beyond_its_debt_makes_room(): void
    {
        $this->orders->cancel($this->cashier, $this->take('100'), 'المركز أُغلق هذا الأسبوع');
        $delivered = $this->take('100');
        $this->orders->deliver($this->cashier, $delivered, '100', (string) Str::uuid());
        $this->assertSame('500.00', $this->orders->creditUse($this->shelter)['used']);

        // Paid 700 for 500: 200 of credit leaves room past the limit itself.
        app(InstitutionPaymentService::class)->receive($this->cashier, $this->shelter, '700', PaymentMethod::Cash, null, null, null, (string) Str::uuid());
        $this->assertSame(['limit' => '1000.00', 'used' => '-200.00', 'room' => '1200.00'], $this->orders->creditUse($this->shelter));
        $this->take('240');
    }

    public function test_a_limit_of_zero_means_it_pays_ahead(): void
    {
        $this->shelter->update(['credit_limit' => '0']);

        $this->assertStringStartsWith('بلغت مركز إيواء الأمل حد دينها', $this->refusal(fn () => $this->take('1')));

        app(InstitutionPaymentService::class)->receive($this->cashier, $this->shelter, '100', PaymentMethod::Cash, null, null, null, (string) Str::uuid());
        $this->take('20');
        $this->assertSame('0.00', $this->orders->creditUse($this->shelter)['room']);
    }

    public function test_an_institution_with_no_limit_takes_any_order(): void
    {
        $school = Customer::factory()->institution()->create();

        $this->take('9999', $school);
        $this->take('9999', $school);

        $this->assertSame(['limit' => null, 'used' => '99990.00', 'room' => null], $this->orders->creditUse($school));
    }

    // ---- Changing and delivering ---------------------------------------------

    public function test_changing_an_order_to_more_needs_room_but_less_or_a_new_time_never_does(): void
    {
        $order = $this->take('150');
        $this->take('40');   // 950 of 1000

        $this->refusal(fn () => $this->orders->update($this->cashier, $order, '2026-11-17 07:00', '161', '5', ''));
        $this->orders->update($this->cashier, $order, '2026-11-17 07:00', '160', '5', '');   // its own 750 + 50 left

        // The owner lowers the limit: the bakery may still move or shrink what it agreed.
        $this->shelter->update(['credit_limit' => '500']);
        $this->orders->update($this->cashier, $order, '2026-11-18 09:00', '160', '5', 'يوم الأربعاء');
        $this->orders->update($this->cashier, $order, '2026-11-18 09:00', '100', '5', '');
        $this->refusal(fn () => $this->orders->update($this->cashier, $order, '2026-11-18 09:00', '100', '5.5', ''));

        $this->assertSame('100.000', $order->fresh()->weight_kg);
    }

    public function test_an_order_taken_is_delivered_whatever_it_comes_to(): void
    {
        $order = $this->take('200');

        $invoice = $this->orders->deliver($this->cashier, $order, '230', (string) Str::uuid());

        $this->assertSame('1150.00', $invoice->total);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertSame('0.00', $this->orders->creditUse($this->shelter)['room']);
    }

    public function test_an_instant_delivery_past_the_limit_leaves_nothing_behind(): void
    {
        $this->take('150');

        $this->refusal(fn () => $this->orders->deliverNow($this->cashier, $this->shelter, Product::query()->sole(), '60', '5', '', (string) Str::uuid()));

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(0, $this->shelter->invoices()->count());
    }

    // ---- Who sets it ----------------------------------------------------------

    public function test_whoever_may_set_debt_limits_sets_one_and_it_is_logged(): void
    {
        $accountant = User::factory()->create(['name' => 'منى'])->assignRole(DefaultRole::Accountant);
        $accountant->givePermissionTo(Permission::SetCreditLimits->value);

        app(CustomerService::class)->save($accountant, $this->shelter, [...$this->input($this->shelter), 'credit_limit' => '٢٥٠٠٫٥']);
        $this->assertSame('2500.50', $this->shelter->fresh()->credit_limit);

        app(CustomerService::class)->save($accountant, $this->shelter, [...$this->input($this->shelter), 'credit_limit' => '']);
        $this->assertNull($this->shelter->fresh()->credit_limit);

        $entries = Activity::query()->where('description', ActivityDescription::CustomerUpdated->value)->orderBy('id')->get()
            ->map(fn (Activity $activity): array => collect((new ActivityEntry($activity))->changes())
                ->map(fn (array $change): array => [$change['label'], $change['old'], $change['new']])->all());
        $this->assertSame([['حد الدين', Money::display('1000.00'), Money::display('2500.50')]], $entries[0]);
        $this->assertSame([['حد الدين', Money::display('2500.50'), 'بلا حد']], $entries[1]);
    }

    public function test_anyone_else_saves_the_institution_with_its_limit_as_it_was(): void
    {
        $customers = app(CustomerService::class);

        $customers->save($this->cashier, $this->shelter, [...$this->input($this->shelter), 'address' => 'حي الرمال', 'credit_limit' => '1000.00']);
        $this->assertSame('حي الرمال', $this->shelter->fresh()->address);

        foreach (['5000', ''] as $tampered) {
            try {
                $customers->save($this->cashier, $this->shelter, [...$this->input($this->shelter), 'credit_limit' => $tampered]);
                $this->fail('A cashier changed the debt limit.');
            } catch (ValidationException $exception) {
                $this->assertSame(['حد الدين يضبطه من يملك صلاحية «ضبط حد دين المؤسسات».'], $exception->errors()['credit_limit']);
            }
        }

        $this->expectException(ValidationException::class);
        $customers->save($this->cashier, null, ['type' => 'institution', 'name' => 'مدرسة', 'phone' => '0599333444', 'credit_limit' => '300']);
    }

    public function test_only_an_institution_has_a_limit_and_it_is_an_amount(): void
    {
        $customers = app(CustomerService::class);

        $person = $customers->save($this->cashier, null, ['type' => 'individual', 'name' => 'أبو محمد', 'phone' => '0599555666', 'credit_limit' => '300']);
        $this->assertNull($person->credit_limit);

        foreach (['-5', '1,000', '12.345', 'ألف'] as $wrong) {
            try {
                $customers->save($this->owner, $this->shelter, [...$this->input($this->shelter), 'credit_limit' => $wrong]);
                $this->fail("Saved a debt limit of {$wrong}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('credit_limit', $exception->errors());
            }
        }

        $this->expectException(QueryException::class);
        DB::table('customers')->where('id', $person->id)->update(['credit_limit' => '100']);
    }

    // ---- The screens ----------------------------------------------------------

    public function test_the_customer_screen_shows_the_field_to_whoever_sets_limits_and_the_limit_to_others(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(CustomerEditor::class, ['customer' => $this->shelter])
            ->assertSet('form.credit_limit', '1000')
            ->assertSee('حد الدين بالشيكل (اختياري)')
            ->set('form.credit_limit', '1500')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('1500.00', $this->shelter->fresh()->credit_limit);

        $this->actingAs($this->cashier);
        Livewire::test(CustomerEditor::class, ['customer' => $this->shelter->fresh()])
            ->assertDontSee('حد الدين بالشيكل (اختياري)')
            ->assertSeeText('يضبطه من يملك صلاحية «ضبط حد دين المؤسسات»')
            ->set('form.credit_limit', '9000')
            ->call('save')
            ->assertHasErrors('form.credit_limit');
        $this->assertSame('1500.00', $this->shelter->fresh()->credit_limit);
    }

    public function test_the_order_screen_shows_the_room_and_puts_a_refusal_under_it(): void
    {
        $this->take('150');
        $this->actingAs($this->cashier);

        Livewire::test(OrderEditor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->assertSeeText('يتسع لطلب حتى '.Money::display('250.00'))
            ->set('weightKg', '60')
            ->set('unitPrice', '5')
            ->call('save')
            ->assertHasErrors('weightKg')
            ->assertSeeText('فلا يتسع إلا لطلب بـ '.Money::display('250.00'))
            ->call('reviewNow')
            ->assertHasErrors('weightKg')
            ->assertSet('reviewingNow', false);

        // Its own order is left out of what it already has open.
        Livewire::test(OrderEditor::class, ['order' => Order::query()->sole()])
            ->assertSeeText('يتسع لهذا الطلب حتى '.Money::display('1000.00'));

        $this->shelter->update(['credit_limit' => '700']);
        Livewire::test(OrderEditor::class)
            ->call('chooseCustomer', $this->shelter->id)
            ->assertSeeText('بلغت حدها، فلا يتسع لطلب جديد');
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Customer $customer): array
    {
        return [
            'type' => CustomerType::Institution->value,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'contact_person' => $customer->contact_person,
            'address' => $customer->address,
            'notes' => '',
            'payment_terms_days' => '',
            'credit_limit' => (string) $customer->credit_limit,
        ];
    }
}
