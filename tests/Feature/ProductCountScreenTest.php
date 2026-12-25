<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\ProductCounts\Index;
use App\Models\Customer;
use App\Models\Material;
use App\Models\Order;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\User;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Part 5.7: the bread count screen. The sum from the records, the
 * difference while typing, the warning past the limit, and the history.
 */
class ProductCountScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $monitor;

    private User $cashier;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-17 21:00', 'Asia/Gaza'));

        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->monitor = User::factory()->create(['name' => 'أم خالد'])->assignRole(DefaultRole::Monitor);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->bread = Product::query()->where('name', 'خبز بلدي')->sole();

        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $owner->id]);
        app(StockService::class)->record(Material::flour(), StockDirection::In, '1000', StockMovementType::Purchase, $owner);

        $this->actingAs($this->monitor);
    }

    /** The opening on Tuesday night, then on Wednesday 50 kg baked and 12 sold; the count at 21:00. */
    private function aDayAfterTheOpening(): void
    {
        app(ProductCountService::class)->record($this->monitor, $this->bread, '10', '', '', (string) Str::uuid());

        $this->travelTo(Carbon::parse('2026-11-18 06:00', 'Asia/Gaza'));
        app(ProductionService::class)->record(
            User::factory()->create()->assignRole(DefaultRole::ProductionManager),
            $this->bread, '50', '50', '0', [], (string) Str::uuid(),
        );
        app(ShiftService::class)->open($this->cashier, '0.00');
        app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), '12', PaymentMethod::Cash);

        $this->travelTo(Carbon::parse('2026-11-18 21:00', 'Asia/Gaza'));
    }

    public function test_the_first_count_is_the_opening_balance(): void
    {
        Livewire::test(Index::class)
            ->assertSee('أول عدّ: الرصيد الافتتاحي')
            ->assertSee('حفظ الرصيد الافتتاحي')
            ->assertDontSee('التالف المرمي')
            ->set('actualKg', '١٠')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'سُجّل الرصيد الافتتاحي لـخبز بلدي: 10 كغ.', type: 'success')
            ->assertSee('عُدّ خبز بلدي في يوم العمل هذا')
            ->assertSee('رصيد افتتاحي');

        $this->assertTrue(ProductCount::query()->sole()->is_opening);
    }

    public function test_the_sum_and_the_difference_show_while_typing_and_the_count_is_saved(): void
    {
        $this->aDayAfterTheOpening();

        // 10 + 50 − 12 − 1 = 47 should be left.
        Livewire::test(Index::class)
            ->assertViewHas('preview', fn (array $preview): bool => $preview['opening'] === '10.000' && $preview['produced'] === '50.000' && $preview['sold'] === '12.000')
            ->assertViewHas('expected', '48.000')
            ->set('wasteKg', '1')
            ->assertViewHas('expected', '47.000')
            ->assertSee('سبب التالف')
            ->set('actualKg', '46.5')
            ->assertViewHas('difference', '-0.500')
            ->assertViewHas('overLimit', false)
            ->assertSee('خبز خرج دون تسجيل')
            ->call('save')
            ->assertHasErrors('wasteReason')   // waste needs its reason
            ->set('wasteReason', 'خبز بائت من الأمس')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('actualKg', '')
            ->assertDispatched('toast', message: "سُجّل العدّ: المتوقع 47 كغ، والفعلي 46.5 كغ، والفرق \u{2066}-0.5\u{2069} كغ.", type: 'success')
            ->assertSee('خبز بائت من الأمس')
            ->assertDontSee('فوق الحد</span>', false);

        $count = ProductCount::query()->latest('id')->first();
        $this->assertSame('-0.500', $count->difference_kg);
        $this->assertSame($this->monitor->id, $count->counted_by);
    }

    public function test_bread_ready_for_an_institution_but_not_delivered_is_pointed_out(): void
    {
        $this->aDayAfterTheOpening();
        $school = Customer::factory()->institution()->create(['name' => 'مدرسة النور']);
        $ready = ['customer_id' => $school->id, 'product_id' => $this->bread->id, 'status' => OrderStatus::Ready];
        Order::factory()->create([...$ready, 'weight_kg' => '20.000']);
        Order::factory()->create([...$ready, 'weight_kg' => '5.500']);
        // Not ready, or another bread: not on this shelf yet.
        Order::factory()->create([...$ready, 'status' => OrderStatus::Preparing]);
        Order::factory()->create([...$ready, 'product_id' => Product::factory()->create()->id]);

        Livewire::test(Index::class)
            ->assertSeeText('خبز جاهز لم يُسلَّم بعد: 25.5 كغ')
            ->assertSeeTextInOrder(['مدرسة النور', '20 كغ', 'مدرسة النور', '5.5 كغ'])
            ->assertSeeText('زِنه مع الباقي');
    }

    public function test_no_ready_order_no_note(): void
    {
        $this->aDayAfterTheOpening();

        Livewire::test(Index::class)->assertDontSeeText('لم يُسلَّم');
    }

    public function test_a_difference_past_the_limit_is_warned_before_saving_and_flagged_after(): void
    {
        $this->aDayAfterTheOpening();   // the limit is 2 kg by default; 48 expected

        Livewire::test(Index::class)
            ->set('actualKg', '45')
            ->assertViewHas('overLimit', true)
            ->assertSee('الفرق فوق الحد المسموح')
            ->call('save')
            ->assertDispatched('toast', message: "سُجّل العدّ: المتوقع 48 كغ، والفعلي 45 كغ، والفرق \u{2066}-3\u{2069} كغ، وهو فوق الحد.", type: 'warning')
            ->assertSee('فوق الحد');

        $this->assertTrue(Index::overLimit('-2.001', '2.000'));
        $this->assertTrue(Index::overLimit('2.500', '2.000'));   // more on the shelf than the records say is flagged too
        $this->assertFalse(Index::overLimit('-2.000', '2.000'));
    }

    public function test_errors_land_on_their_fields(): void
    {
        $this->aDayAfterTheOpening();

        Livewire::test(Index::class)
            ->call('save')
            ->assertHasErrors('actualKg')
            ->set('actualKg', '40')
            ->set('wasteKg', 'كثير')
            ->assertViewHas('expected', null)
            ->call('save')
            ->assertHasErrors('wasteKg');

        $this->assertSame(1, ProductCount::query()->count());
    }

    public function test_the_screen_is_for_whoever_counts_bread(): void
    {
        $this->get(route('product-counts.index'))->assertOk()->assertSee('مطابقة الخبز');

        foreach ([DefaultRole::Cashier, DefaultRole::ProductionManager, DefaultRole::Accountant] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('product-counts.index'))
                ->assertForbidden();
        }
    }
}
