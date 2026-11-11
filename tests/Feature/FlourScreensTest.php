<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\PriceType;
use App\Livewire\Flour\Index;
use App\Livewire\Flour\Receive;
use App\Livewire\Flour\Show;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Price;
use App\Models\Shift;
use App\Models\User;
use App\Services\FlourService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class FlourScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private User $monitor;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->monitor = User::factory()->create(['name' => 'المراقب'])->assignRole(DefaultRole::Monitor);
        Shift::factory()->for($this->cashier)->create();

        foreach ([[PriceType::BakingFeePerKg, '2.00'], [PriceType::BakingFeePerBag, '40.00']] as [$type, $value]) {
            Price::factory()->ofType($type, $value)->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $owner->id]);
        }

        $this->customer = Customer::factory()->create(['name' => 'أم محمد', 'phone' => '0599123456']);
        $this->actingAs($this->cashier);
    }

    private function received(string $kg = '25'): FlourDeposit
    {
        return app(FlourService::class)->receive($this->cashier, $this->customer, $kg, FlourPricingMode::PerKilogram);
    }

    // ---- Access ------------------------------------------------------------------------

    public function test_cashiers_and_inspectors_reach_the_flour_service_others_do_not(): void
    {
        $this->get(route('flour.index'))->assertOk()->assertSee(route('flour.receive'));
        $this->get(route('home'))->assertSee(route('flour.index'));

        // The inspector sees the service but does not receive flour.
        $this->actingAs($this->monitor)->get(route('flour.index'))->assertOk()->assertDontSee(route('flour.receive'));
        $this->actingAs($this->monitor)->get(route('flour.receive'))->assertForbidden();

        $productionManager = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->actingAs($productionManager)->get(route('flour.index'))->assertForbidden();
        $this->actingAs($productionManager)->get(route('flour.show', $this->received()))->assertForbidden();
    }

    // ---- Receiving -----------------------------------------------------------------------

    public function test_a_registered_customer_is_found_by_phone_and_the_flour_received(): void
    {
        Livewire::test(Receive::class)
            ->set('customerSearch', '٠٥٩٩١٢')
            ->assertSee('أم محمد')
            ->call('chooseCustomer', $this->customer->id)
            ->assertSet('customerId', $this->customer->id)
            ->set('flourKg', '٢٥٫٥')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('flour.show', FlourDeposit::query()->sole()));

        $deposit = FlourDeposit::query()->sole();
        $this->assertSame('25.500', $deposit->flour_kg);
        $this->assertTrue($deposit->customer->is($this->customer));
        $this->assertSame([['message' => 'استُلم الطحين: إيصال 1. بانتظار الفحص.', 'type' => 'success']], session('toasts'));
    }

    public function test_a_new_customer_is_added_on_the_spot(): void
    {
        Livewire::test(Receive::class)
            ->set('customerSearch', '0597000111')
            ->assertSee('زبون جديد غير مسجل')
            ->call('startAddingCustomer')
            ->assertSet('newPhone', '0597000111')
            ->set('newName', 'أبو سالم')
            ->set('flourKg', '10')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('أبو سالم', FlourDeposit::query()->sole()->customer->name);
    }

    public function test_the_customer_and_the_weight_are_required(): void
    {
        Livewire::test(Receive::class)
            ->set('flourKg', '25')
            ->call('save')
            ->assertHasErrors('customer');

        Livewire::test(Receive::class)
            ->call('chooseCustomer', $this->customer->id)
            ->set('flourKg', 'abc')
            ->call('save')
            ->assertHasErrors('flourKg');

        $this->assertSame(0, FlourDeposit::count());
    }

    public function test_by_the_bag_a_heavier_deposit_is_flagged(): void
    {
        Livewire::test(Receive::class)
            ->set('pricingMode', 'bag')
            ->set('bagsCount', '2')
            ->set('flourKg', '50')
            ->assertDontSee('الأعدل أن يُحاسَب')
            ->set('flourKg', '53')
            ->assertSee('الأعدل أن يُحاسَب الزبون بالكيلو');
    }

    public function test_the_browser_cannot_pick_an_archived_customer_or_set_one_directly(): void
    {
        $archived = Customer::factory()->create(['is_active' => false]);

        Livewire::test(Receive::class)
            ->call('chooseCustomer', $archived->id)
            ->assertSet('customerId', null);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Receive::class)->set('customerId', $archived->id);
    }

    // ---- Inspecting and paying -----------------------------------------------------------------

    public function test_the_inspector_accepts_and_the_cashier_then_takes_the_fee(): void
    {
        $deposit = $this->received('25');

        // The cashier waits for the inspection.
        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $deposit])
            ->assertSee('بانتظار فحص المراقب')
            ->assertDontSee('دفع الأجرة');

        Livewire::actingAs($this->monitor)->test(Show::class, ['deposit' => $deposit])
            ->call('accept')
            ->assertDispatched('toast', message: 'قُبل الطحين. بانتظار دفع الأجرة.', type: 'success');

        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $deposit])
            ->assertSee('دفع الأجرة')
            ->assertSee('50.00')                          // 25 × 2.00
            ->call('pay')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'دُفعت الأجرة 50.00 ₪، ورصيد الخبز 25 كغ.', type: 'success')
            ->assertSee('رصيد الخبز المتبقي');

        $this->assertSame(FlourDepositStatus::Active, $deposit->fresh()->status);
    }

    public function test_the_inspector_rejects_with_a_reason(): void
    {
        $deposit = $this->received();

        Livewire::actingAs($this->monitor)->test(Show::class, ['deposit' => $deposit])
            ->set('rejecting', true)
            ->call('reject')
            ->assertHasErrors('rejectionReason')
            ->set('rejectionReason', 'رطب')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertSee('مرفوض:')
            ->assertSee('رطب');

        $this->assertSame(FlourDepositStatus::Rejected, $deposit->fresh()->status);
    }

    public function test_a_cashier_cannot_inspect_from_the_browser(): void
    {
        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $this->received()])
            ->assertDontSeeHtml('wire:click="accept"')
            ->call('accept')
            ->assertForbidden();
    }

    public function test_without_a_shift_the_fee_is_taken_by_transfer(): void
    {
        $deposit = app(FlourService::class)->inspect($this->received(), $this->monitor, true);
        $noShift = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($noShift)->test(Show::class, ['deposit' => $deposit])
            ->assertSet('method', 'transfer')
            ->call('pay')
            ->assertHasErrors('transferMethodId');
    }

    // ---- The hub -----------------------------------------------------------------------------------

    public function test_the_hub_lists_flour_waiting_for_inspection_and_for_payment(): void
    {
        $pending = $this->received('10');
        $accepted = app(FlourService::class)->inspect($this->received('20'), $this->monitor, true);

        Livewire::actingAs($this->monitor)->test(Index::class)
            ->assertSeeInOrder(['بانتظار الفحص', 'إيصال '.$pending->receipt_number, 'مقبول بانتظار الدفع', 'إيصال '.$accepted->receipt_number])
            ->assertSee('فحص');

        Livewire::actingAs($this->cashier)->test(Index::class)->assertSee('دفع الأجرة');
    }
}
