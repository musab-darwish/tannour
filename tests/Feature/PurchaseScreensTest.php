<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Livewire\Materials\Show as MaterialShow;
use App\Livewire\Purchases\Create;
use App\Livewire\Purchases\Index;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Supplier $mill;

    private Material $yeast;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->mill = Supplier::factory()->create(['name' => 'مطحنة القدس']);
        $this->yeast = app(MaterialService::class)->create($this->accountant, 'خميرة', 'kg', '0');
        $this->actingAs($this->accountant);
    }

    private function buy(string $reference = 'INV-7'): Purchase
    {
        return app(PurchaseService::class)->record($this->accountant, $this->mill, today()->toDateString(), [
            ['material_id' => $this->yeast->id, 'quantity' => '10', 'total' => '85'],
        ], (string) Str::uuid(), $reference);
    }

    public function test_a_bill_is_entered_reviewed_then_recorded(): void
    {
        $page = Livewire::test(Create::class)
            ->call('save')   // no review yet: nothing happens
            ->set('supplierId', (string) $this->mill->id)
            ->set('supplierReference', 'inv-٩')
            ->set('lines.0.material_id', (string) $this->yeast->id)
            ->set('lines.0.quantity', '١٠')
            ->set('lines.0.total', '85')
            ->call('addLine')
            ->set('lines.1.material_id', (string) Material::flour()->id)
            ->set('lines.1.bags', '4')   // × 25 kg from the settings
            ->assertSet('lines.1.quantity', '100')
            ->set('lines.1.total', '250')
            ->assertSee('335.00')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSet('reviewing', true)
            ->assertSee(['مراجعة فاتورة الشراء', 'INV-9', '8.5', '2.5', 'تسجيل الفاتورة']);

        $this->assertSame(0, Purchase::count());

        $page->call('save')->assertRedirect(route('purchases.show', Purchase::query()->sole()));

        $purchase = Purchase::query()->sole();
        $this->assertSame('335.00', $purchase->total);
        $this->assertSame('100.000', app(StockService::class)->balance(Material::flour()));
    }

    public function test_errors_land_on_their_fields(): void
    {
        Livewire::test(Create::class)
            ->call('review')
            ->assertHasErrors('supplierId')
            ->set('supplierId', (string) $this->mill->id)
            ->call('review')
            ->assertHasErrors('lines.0.material_id')
            ->set('lines.0.material_id', (string) $this->yeast->id)
            ->set('lines.0.quantity', 'abc')
            ->call('review')
            ->assertHasErrors('lines.0.quantity')
            ->set('lines.0.quantity', '1')
            ->set('lines.0.total', '1')
            ->set('purchasedOn', today()->addDay()->toDateString())
            ->call('review')
            ->assertHasErrors('purchasedOn')
            ->assertSet('reviewing', false);
    }

    public function test_the_same_paper_twice_is_warned_about_in_the_review(): void
    {
        $first = $this->buy('INV-7');

        Livewire::test(Create::class)
            ->set('supplierId', (string) $this->mill->id)
            ->set('supplierReference', ' inv-7 ')
            ->set('lines.0.material_id', (string) $this->yeast->id)
            ->set('lines.0.quantity', '10')
            ->set('lines.0.total', '85')
            ->call('review')
            ->assertSee("مشتريات {$first->number}")
            ->assertSee('تسجيل رغم ذلك');
    }

    public function test_lines_are_added_and_removed_but_never_below_one(): void
    {
        Livewire::test(Create::class)
            ->call('removeLine', 0)
            ->assertCount('lines', 1)
            ->call('addLine')
            ->call('addLine')
            ->assertCount('lines', 3)
            ->set('lines.1.total', 'second')
            ->call('removeLine', 0)
            ->assertCount('lines', 2)
            ->assertSet('lines.0.total', 'second');
    }

    public function test_the_list_searches_filters_and_shows_what_is_owed(): void
    {
        $seven = $this->buy('INV-7');
        $other = app(PurchaseService::class)->record($this->accountant, Supplier::factory()->create(['name' => 'موزع الخميرة']), today()->toDateString(), [
            ['material_id' => $this->yeast->id, 'quantity' => '1', 'total' => '9'],
        ], (string) Str::uuid());

        Livewire::test(Index::class)
            ->assertSee(['مشتريات '.$seven->number, 'مشتريات '.$other->number, '94.00'])
            ->set('search', 'inv-٧')
            ->assertSee('مشتريات '.$seven->number)
            ->assertDontSee('مشتريات '.$other->number)
            ->set('search', (string) $other->number)
            ->assertSee('مشتريات '.$other->number)
            ->assertDontSee('مشتريات '.$seven->number)
            ->set('search', '')
            ->set('supplier', (string) $this->mill->id)
            ->assertDontSee('مشتريات '.$other->number);

        $this->get(route('purchases.index', ['status' => "x' OR 1=1", 'supplier' => 'abc', 'q' => str_repeat('ا', 300)]))->assertOk();
    }

    public function test_the_purchase_page_shows_each_line_and_what_is_owed(): void
    {
        $purchase = $this->buy();

        $this->get(route('purchases.show', $purchase))
            ->assertOk()
            ->assertSeeInOrder(['مشتريات '.$purchase->number, 'مطحنة القدس', 'INV-7', 'خميرة', '10', '8.5', '85.00', 'المتبقي للمورد', '85.00']);
    }

    public function test_purchases_are_for_whoever_manages_them(): void
    {
        $purchase = $this->buy();
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        foreach ([route('purchases.index'), route('purchases.create'), route('purchases.show', $purchase)] as $url) {
            $this->actingAs($cashier)->get($url)->assertForbidden();
        }
    }

    public function test_a_material_s_movement_links_to_its_purchase(): void
    {
        $purchase = $this->buy();

        Livewire::test(MaterialShow::class, ['material' => $this->yeast])
            ->assertSee(['شراء', "مشتريات {$purchase->number}"])
            ->assertSee(route('purchases.show', $purchase));
    }
}
