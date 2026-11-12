<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Materials\Show;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Material;
use App\Models\Price;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class MaterialMovementsTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private User $cashier;

    private StockService $stock;

    private Material $oil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create(['name' => 'المحاسب'])->assignRole(DefaultRole::Accountant);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->stock = app(StockService::class);
        $this->oil = app(MaterialService::class)->create($this->accountant, 'زيت', 'l', '0');
        $this->stock->record($this->oil, StockDirection::In, '20', StockMovementType::FlourDeposit, $this->accountant);
    }

    public function test_spoiled_stock_leaves_with_its_reason_and_is_logged(): void
    {
        $movement = $this->stock->writeOff($this->oil, $this->accountant, '٢٫٥', '  انسكب البرميل ');

        $this->assertSame(StockDirection::Out, $movement->direction);
        $this->assertSame(StockMovementType::Damage, $movement->type);
        $this->assertSame('2.500', $movement->quantity);
        $this->assertSame('انسكب البرميل', $movement->note);
        $this->assertSame('17.500', $this->stock->balance($this->oil));

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::StockWrittenOff->value)->sole());
        $rows = collect($entry->changes())->keyBy('label');
        $this->assertSame('زيت', $entry->subjectName());
        $this->assertSame('2.5 لتر', $rows['الكمية']['new']);
        $this->assertSame('انسكب البرميل', $rows['السبب']['new']);
    }

    public function test_a_write_off_needs_a_reason_a_quantity_and_the_stock_to_cover_it(): void
    {
        foreach ([['2', 'خط'], ['0', 'انسكب'], ['abc', 'انسكب'], ['20.001', 'انسكب']] as [$quantity, $reason]) {
            try {
                $this->stock->writeOff($this->oil, $this->accountant, $quantity, $reason);
                $this->fail("Wrote off {$quantity} for «{$reason}».");
            } catch (ValidationException) {
            }
        }

        $this->assertSame('20.000', $this->stock->balance($this->oil));
        $this->assertSame(0, Activity::where('description', ActivityDescription::StockWrittenOff->value)->count());
    }

    public function test_only_whoever_manages_purchases_writes_stock_off(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->stock->writeOff($this->oil, $this->cashier, '1', 'انسكب');
    }

    public function test_each_movement_shows_the_balance_right_after_it_on_every_page(): void
    {
        foreach (range(1, 30) as $i) {
            $this->stock->record($this->oil, $i % 3 === 0 ? StockDirection::Out : StockDirection::In, '1', StockMovementType::FlourDeposit, $this->accountant);
        }

        // 20 + 20 in − 10 out = 30 now; the oldest is the first 20 litres.
        $history = $this->stock->history($this->oil);
        $newest = (clone $history)->first();
        $oldest = (clone $history)->reorder('id')->first();
        $this->assertSame('30.000', bcadd((string) $newest->balance_after, '0', 3));
        $this->assertSame('20.000', bcadd((string) $oldest->balance_after, '0', 3));

        $secondPage = (clone $history)->paginate(25, page: 2);
        $this->assertSame(31, $secondPage->total());
        $this->assertCount(6, $secondPage->items());
        $this->assertSame('20.000', bcadd((string) collect($secondPage->items())->last()->balance_after, '0', 3));

        // Each balance follows the one before it.
        $all = (clone $history)->reorder('id')->get();
        $running = '0';
        foreach ($all as $movement) {
            $running = $movement->direction === StockDirection::In ? bcadd($running, $movement->quantity, 3) : bcsub($running, $movement->quantity, 3);
            $this->assertSame($running, bcadd((string) $movement->balance_after, '0', 3));
        }
    }

    public function test_the_page_reviews_then_writes_off(): void
    {
        $page = Livewire::actingAs($this->accountant)->test(Show::class, ['material' => $this->oil])
            ->call('writeOff');   // no review yet: nothing happens
        $this->assertSame(1, StockMovement::count());

        $page->set('damageQuantity', '25')
            ->set('damageReason', 'انسكب')
            ->call('reviewDamage')
            ->assertHasErrors(['damageQuantity'])
            ->set('damageQuantity', '٥')
            ->call('reviewDamage')
            ->assertHasNoErrors()
            ->assertSet('reviewingDamage', true)
            ->assertSee('ويبقى')
            ->call('writeOff')
            ->assertSet('reviewingDamage', false)
            ->assertSee(['تالف', 'انسكب', '−5', '15']);

        $this->assertSame('15.000', $this->stock->balance($this->oil));
    }

    public function test_a_cashier_sees_the_movements_but_records_no_damage(): void
    {
        Livewire::actingAs($this->cashier)->test(Show::class, ['material' => $this->oil])
            ->assertSee('الحركات')
            ->assertDontSee('تسجيل تالف')
            ->set('damageQuantity', '1')
            ->set('damageReason', 'انسكب')
            ->call('reviewDamage')
            ->assertForbidden();

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))
            ->get(route('materials.show', $this->oil))
            ->assertForbidden();
    }

    public function test_a_movement_names_what_caused_it(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        Shift::factory()->for($this->cashier)->create();
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $owner->id]);
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->cashier, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $owner, true);
        $deposit = $flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);

        // The cashier works the flour service: the receipt is a link for them.
        Livewire::actingAs($this->cashier)->test(Show::class, ['material' => Material::flour()])
            ->assertSee('إيداع طحين زبون')
            ->assertSee("إيصال طحين {$deposit->receipt_number}")
            ->assertSee(route('flour.show', $deposit));

        // The accountant does not: the receipt is named, not linked.
        Livewire::actingAs($this->accountant)->test(Show::class, ['material' => Material::flour()])
            ->assertSee("إيصال طحين {$deposit->receipt_number}")
            ->assertDontSee(route('flour.show', $deposit));
    }
}
