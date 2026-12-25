<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\SettingKey;
use App\Livewire\Flour\Deposits;
use App\Livewire\Flour\Index;
use App\Livewire\Home;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Price;
use App\Models\Shift;
use App\Models\User;
use App\Services\FlourService;
use App\Services\SettingsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class FlourDepositListTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private FlourService $flour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subYear())->create(['product_id' => null, 'created_by' => $this->owner->id]);

        $this->flour = app(FlourService::class);
    }

    private function paid(string $kg, string $name = 'أم محمد'): FlourDeposit
    {
        $deposit = $this->flour->receive($this->cashier, Customer::factory()->create(['name' => $name]), $kg, FlourPricingMode::PerKilogram);
        $this->flour->inspect($deposit, $this->owner, true);

        return $this->flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);
    }

    private function withdraw(FlourDeposit $deposit, string $kg): void
    {
        $this->flour->withdraw($deposit, $this->cashier, $kg, (string) Str::uuid());
    }

    /**
     * @param  array<string, string>  $changes
     */
    private function setting(array $changes): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, ...$changes], $this->owner);
    }

    /** The store less the flour still owed back as bread, each balance at the ratio of the day it was paid. */
    public function test_the_bakery_owns_the_store_less_what_customers_are_owed(): void
    {
        $first = $this->paid('25');
        $this->paid('10');
        $this->withdraw($first, '5');

        $this->setting([SettingKey::FlourToBreadRatio->value => '1.25']);
        $third = $this->paid('8');   // 10 kg of bread owed
        $this->withdraw($third, '5');   // 5 kg of bread left: 4 kg of flour

        // Store: 25 + 10 + 8 = 43. Owed: 20 + 10 + 4 = 34.
        $this->assertSame(['in_store' => '43.000', 'owed' => '34.000', 'initiatives' => '0.000', 'bakery' => '9.000'], $this->flour->flourHeld());
    }

    public function test_closed_and_cancelled_deposits_owe_nothing(): void
    {
        $closed = $this->paid('10');
        $this->withdraw($closed, '10');
        $unpaid = $this->flour->receive($this->cashier, Customer::factory()->create(), '30', FlourPricingMode::PerKilogram);
        $this->flour->cancel($unpaid, $this->cashier, 'رحل الزبون');

        $this->assertSame(['in_store' => '10.000', 'owed' => '0.000', 'initiatives' => '0.000', 'bakery' => '10.000'], $this->flour->flourHeld());
    }

    public function test_a_balance_nobody_drew_from_for_the_set_days_is_stale(): void
    {
        $this->travelTo(now()->subDays(40));
        $untouched = $this->paid('10', 'نسيه صاحبه');
        $drawnLongAgo = $this->paid('10', 'سحب مرة قديماً');
        $this->travel(5)->days();
        $this->withdraw($drawnLongAgo, '2');
        $drawnLately = $this->paid('10', 'يسحب دائماً');
        $this->travelBack();
        $this->withdraw($drawnLately, '2');
        $this->paid('10', 'دفع اليوم');

        $stale = fn (): array => FlourDeposit::query()->stale((int) app(SettingsService::class)->get(SettingKey::StaleDepositDays))
            ->orderBy('id')->pluck('id')->all();

        $this->assertSame([$untouched->id, $drawnLongAgo->id], $stale());

        // Only an alert, set by the owner: never expired.
        $this->setting([SettingKey::StaleDepositDays->value => '٦٠']);
        $this->assertSame('60', app(SettingsService::class)->get(SettingKey::StaleDepositDays));
        $this->assertSame([], $stale());
        $this->assertTrue($untouched->fresh()->isActive());
    }

    public function test_the_list_shows_active_deposits_by_default_and_filters_the_rest(): void
    {
        $active = $this->paid('10', 'سعاد');
        $closed = $this->paid('5', 'خليل');
        $this->withdraw($closed, '5');
        $this->travelTo(now()->subDays(40));
        $stale = $this->paid('10', 'منير');
        $this->travelBack();

        Livewire::actingAs($this->cashier)->test(Deposits::class)
            ->assertSee(['سعاد', 'منير', 'الإيصالات الفعّالة'])
            ->assertDontSee('خليل')
            ->set('status', 'all')
            ->assertSee(['سعاد', 'خليل'])
            ->set('status', 'closed')
            ->assertSee('خليل')
            ->assertDontSee('سعاد')
            ->set('status', 'active')
            ->set('staleOnly', true)
            ->assertSee('منير')
            ->assertDontSee('سعاد')
            ->set('staleOnly', false)
            ->set('search', (string) $active->receipt_number)
            ->assertSee('سعاد')
            ->assertDontSee('منير');

        $this->assertTrue($stale->isActive());
    }

    public function test_the_filters_in_the_address_bar_are_untrusted(): void
    {
        $this->paid('10', 'نشط');

        $this->actingAs($this->cashier)
            ->get(route('flour.deposits', ['status' => "x' OR 1=1", 'stale' => 'abc', 'q' => str_repeat('ا', 300)]))
            ->assertOk();
    }

    public function test_only_the_flour_service_sees_the_list(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Monitor))->get(route('flour.deposits'))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))->get(route('flour.deposits'))->assertForbidden();
    }

    public function test_the_flour_service_page_points_to_stale_balances(): void
    {
        Livewire::actingAs($this->cashier)->test(Index::class)->assertDontSee('أرصدة راكدة');

        $this->travelTo(now()->subDays(31));
        $this->paid('10');
        $this->travelBack();

        Livewire::actingAs($this->cashier)->test(Index::class)
            ->assertSee('أرصدة راكدة')
            ->assertSee(route('flour.deposits', ['stale' => 1]))
            ->assertSeeText('منذ 30 يوماً أو أكثر');

        $this->setting([SettingKey::StaleDepositDays->value => '7']);
        Livewire::actingAs($this->cashier)->test(Index::class)->assertSeeText('منذ 7 أيام أو أكثر');
    }

    public function test_the_home_page_shows_the_bakery_s_own_flour_to_whoever_sees_the_figures(): void
    {
        $this->paid('25');

        Livewire::actingAs($this->owner)->test(Home::class)->assertSee(['طحين المخبز الفعلي', 'أرصدة الزبائن']);
        Livewire::actingAs($this->cashier)->test(Home::class)->assertDontSee('طحين المخبز الفعلي');
    }
}
