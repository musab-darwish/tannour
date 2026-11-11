<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\Flour\Show;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Price;
use App\Models\Shift;
use App\Models\User;
use App\Services\FlourService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class FlourPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private FlourService $flour;

    private FlourDeposit $deposit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $this->owner->id]);

        $this->flour = app(FlourService::class);
        $customer = Customer::factory()->create(['name' => 'أم محمد']);
        $deposit = $this->flour->receive($this->cashier, $customer, '25', FlourPricingMode::PerKilogram);
        $this->flour->inspect($deposit, $this->owner, true);
        $this->deposit = $this->flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);

        $this->actingAs($this->cashier);
    }

    public function test_the_fee_invoice_doubles_as_the_flour_receipt(): void
    {
        $this->get(route('invoices.print', $this->deposit->invoice_id))
            ->assertOk()
            ->assertSeeInOrder([
                'الزبون', 'أم محمد',
                'أجرة خبز 25 كغ طحين (إيصال 1)', '50.00 شيكل',
                'إيصال الطحين', '1',
                'رصيد الخبز المستحق', '25', 'كغ',
                'المتبقي عند الطباعة', '25', 'كغ',
                'احتفظ بالإيصال',
            ]);
    }

    public function test_any_flour_cashier_reprints_a_lost_receipt(): void
    {
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($this->cashier)->get(route('invoices.print', $this->deposit->invoice_id))->assertDontSee('نسخة');

        // The customer lost it: a colleague prints it again, marked as a copy.
        $this->actingAs($colleague)->get(route('invoices.print', $this->deposit->invoice_id))
            ->assertOk()
            ->assertSee('نسخة رقم 1');

        // A direct sale's invoice stays the issuing cashier's own.
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Monitor))
            ->get(route('invoices.print', $this->deposit->invoice_id))
            ->assertForbidden();
    }

    public function test_a_withdrawal_slip_shows_what_was_taken_and_what_was_left_then(): void
    {
        $first = $this->flour->withdraw($this->deposit, $this->cashier, '10', (string) Str::uuid());
        $this->flour->withdraw($this->deposit, $this->cashier, '15', (string) Str::uuid());

        // Printed again after a later withdrawal, it still tells the truth of its moment.
        $this->get(route('flour.withdrawals.print', $first))
            ->assertOk()
            ->assertSeeInOrder(['قسيمة سحب خبز', 'إيصال الطحين', '1', 'أم محمد', 'سلّمه', 'سامي', 'المسحوب', '10', 'المتبقي بعده', '15'])
            ->assertDontSee('انتهى الرصيد')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $last = $this->deposit->withdrawals()->latest('id')->first();
        $this->get(route('flour.withdrawals.print', $last))->assertSee('انتهى الرصيد، وأُغلق الإيصال.');
    }

    public function test_a_corrected_withdrawal_says_so_on_its_slip(): void
    {
        $wrong = $this->flour->withdraw($this->deposit, $this->cashier, '10', (string) Str::uuid());
        $this->flour->correctWithdrawal($wrong, $this->owner, '9', 'كُتب 10 بدل 1');

        $this->get(route('flour.withdrawals.print', $wrong))->assertSee('صُحّح هذا السحب: أُعيد 9 كغ');
    }

    public function test_only_the_flour_service_prints_slips(): void
    {
        $withdrawal = $this->flour->withdraw($this->deposit, $this->cashier, '5', (string) Str::uuid());

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))
            ->get(route('flour.withdrawals.print', $withdrawal))
            ->assertForbidden();
    }

    public function test_the_deposit_page_prints_after_paying_and_after_each_withdrawal(): void
    {
        $deposit = $this->flour->receive($this->cashier, Customer::factory()->create(), '10', FlourPricingMode::PerKilogram);
        $this->flour->inspect($deposit, $this->owner, true);

        $page = Livewire::test(Show::class, ['deposit' => $deposit])->call('pay');
        $page->assertDispatched('print-document', url: route('invoices.print', $deposit->fresh()->invoice_id));

        $page->set('breadKg', '4')->call('reviewWithdrawal')->call('withdraw');
        $page->assertDispatched('print-document', url: route('flour.withdrawals.print', $deposit->withdrawals()->sole()));
    }
}
