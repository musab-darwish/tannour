<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Materials\Index;
use App\Livewire\Materials\Show as MaterialShow;
use App\Livewire\StockCounts\Show as CountShow;
use App\Models\Customer;
use App\Models\Material;
use App\Models\Price;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\StockCountService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MaterialCostTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Supplier $supplier;

    private Material $yeast;

    private PurchaseService $purchases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->supplier = Supplier::factory()->create();
        $this->yeast = app(MaterialService::class)->create($this->accountant, 'خميرة', 'kg', '0');
        $this->purchases = app(PurchaseService::class);
    }

    private function buy(Material $material, string $quantity, string $total): void
    {
        $this->purchases->record($this->accountant, $this->supplier, today()->toDateString(), [
            ['material_id' => $material->id, 'quantity' => $quantity, 'total' => $total],
        ], (string) Str::uuid());
    }

    public function test_the_cost_is_the_weighted_average_of_every_purchase_not_cancelled(): void
    {
        $this->buy($this->yeast, '10', '80');   // 8 a kilo
        $this->buy($this->yeast, '30', '90');   // 3 a kilo
        $cancelled = $this->purchases->record($this->accountant, $this->supplier, today()->toDateString(), [
            ['material_id' => $this->yeast->id, 'quantity' => '100', 'total' => '1000'],
        ], (string) Str::uuid());
        $this->purchases->cancel($this->accountant, $cancelled, 'أُدخلت مرتين');
        $salt = app(MaterialService::class)->create($this->accountant, 'ملح', 'kg', '0');

        // (80 + 90) ÷ (10 + 30) = 4.25, not the plain average of 8 and 3; salt was never bought.
        $this->assertSame([$this->yeast->id => '4.2500'], app(StockService::class)->averageCosts([$this->yeast->id, $salt->id]));
    }

    public function test_the_cost_rounds_half_up_to_four_places(): void
    {
        $this->buy($this->yeast, '3', '2');

        $this->assertSame('0.6667', app(StockService::class)->averageCosts()[$this->yeast->id]);
    }

    public function test_the_store_is_valued_with_only_the_bakery_s_own_flour(): void
    {
        $this->buy(Material::flour(), '100', '250');   // 2.5 a kilo
        $this->buy($this->yeast, '10', '80');

        // A customer's 25 kg of flour, paid for: in the store, but not the bakery's.
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($cashier)->create();
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $owner->id]);
        $flour = app(FlourService::class);
        $deposit = $flour->receive($cashier, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $owner, true);
        $flour->pay($deposit, $cashier, (string) Str::uuid(), PaymentMethod::Cash);

        // 100 kg of the bakery's flour × 2.5 + 10 kg of yeast × 8 = 330.
        Livewire::actingAs($this->accountant)->test(Index::class)
            ->assertSee(['قيمة المخزون', '330.00', 'متوسط التكلفة', '2.5', '250.00', '80.00']);
    }

    public function test_costs_are_for_whoever_manages_purchases_or_sees_profits(): void
    {
        $this->buy($this->yeast, '10', '80');

        Livewire::actingAs($this->accountant)->test(Index::class)->assertSee('قيمة المخزون');
        Livewire::actingAs($this->accountant)->test(MaterialShow::class, ['material' => $this->yeast])->assertSee(['متوسط التكلفة', '8']);

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Livewire::actingAs($cashier)->test(Index::class)->assertDontSee('قيمة المخزون')->assertDontSee('متوسط التكلفة');
        Livewire::actingAs($cashier)->test(MaterialShow::class, ['material' => $this->yeast])->assertDontSee('متوسط التكلفة');
    }

    public function test_a_count_s_differences_are_valued_at_the_average_cost_for_whoever_may_see_it(): void
    {
        $this->buy($this->yeast, '10', '80');
        $this->buy($this->yeast, '30', '90');   // 40 kg at 4.25

        $counts = app(StockCountService::class);
        $count = $counts->start($this->accountant, [$this->yeast->id]);
        $counts->record($this->accountant, $count->items()->sole(), '38');   // 2 kg short: −8.50

        Livewire::actingAs($this->accountant)->test(CountShow::class, ['count' => $count])
            ->assertSee(['قيمة النقص', '-8.50']);

        // Someone who only counts sees the quantities, not what they are worth.
        $counter = User::factory()->create();
        $counter->givePermissionTo(Permission::PerformStockCount->value);

        Livewire::actingAs($counter)->test(CountShow::class, ['count' => $count])
            ->assertSee('-2')
            ->assertDontSee('قيمة النقص')
            ->assertDontSee('-8.50');
    }
}
