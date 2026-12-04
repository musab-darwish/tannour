<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InitiativeDistribution;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\Sales\Counter;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\SubsidizedClaim;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReceiptService;
use App\Services\ProductionService;
use App\Services\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SubsidizedSaleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Initiative $initiative;

    private SaleService $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct(Product::query()->sole())->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);

        $this->initiative = Initiative::factory()->create(['name' => 'خبز الشتاء', 'distribution' => InitiativeDistribution::Subsidized, 'subsidized_price' => '2.50']);
        app(InitiativeReceiptService::class)->receive($this->owner, $this->initiative, Material::flour(), '10', (string) Str::uuid());
        app(ProductionService::class)->record($this->owner, Product::query()->sole(), '10', '10', '', [], (string) Str::uuid(), $this->initiative);

        $this->sales = app(SaleService::class);
    }

    private function sell(string $quantity, ?string $token = null, ?string $discount = null): Invoice
    {
        return $this->sales->sellDirect($this->owner, $token ?? (string) Str::uuid(), $quantity, PaymentMethod::Cash, discount: $discount, discountReason: 'زبون دائم', initiative: $this->initiative);
    }

    private function assertBread(string $kg): void
    {
        $this->assertSame($kg, app(InitiativeBalanceService::class)->breadOf($this->initiative));
    }

    private function assertRefused(string $field, callable $sale): void
    {
        try {
            $sale();
            $this->fail('The sale went through.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(0, Invoice::count());
    }

    public function test_it_sells_at_the_initiatives_price_and_takes_its_bread(): void
    {
        Shift::factory()->for($this->owner)->create();
        $invoice = $this->sell('4');

        $this->assertSame(['10.00', '2.50', $this->initiative->id], [$invoice->total, $invoice->items->sole()->unit_price, $invoice->initiative_id]);
        $this->assertStringContainsString('مدعوم', $invoice->items->sole()->description);
        $this->assertBread('6.000');

        // A usual sale leaves the initiative's bread alone.
        $usual = $this->sales->sellDirect($this->owner, (string) Str::uuid(), '1', PaymentMethod::Cash);
        $this->assertSame('6.50', $usual->total);
        $this->assertBread('6.000');
    }

    public function test_a_cancelled_sale_returns_the_bread(): void
    {
        $shift = Shift::factory()->for($this->owner)->create();
        $invoice = $this->sell('4');
        app(CancellationService::class)->cancel($invoice, $this->owner, 'وزن خاطئ', refundMethod: PaymentMethod::Cash, refundShift: $shift);

        $this->assertBread('10.000');
    }

    public function test_never_more_than_is_left_and_the_last_bread_is_sold_once(): void
    {
        $shift = Shift::factory()->for($this->owner)->create();
        $this->assertRefused('quantity', fn () => $this->sell('10.001'));

        $token = (string) Str::uuid();
        $this->assertTrue($this->sell('10', $token)->is($this->sell('10', $token)));
        $this->assertSame(1, $shift->invoices()->count());
        $this->assertBread('0.000');
    }

    public function test_a_price_above_the_usual_one_a_discount_and_free_bread_are_refused(): void
    {
        Shift::factory()->for($this->owner)->create();

        $this->assertRefused('discount', fn () => $this->sell('4', discount: '1'));

        $this->initiative->update(['subsidized_price' => '25.00']);
        $this->assertRefused('initiative', fn () => $this->sell('1'));

        $this->initiative->update(['distribution' => InitiativeDistribution::Free, 'subsidized_price' => null]);
        $this->assertRefused('initiative', fn () => $this->sell('1'));
    }

    public function test_an_ended_initiative_sells_until_its_bread_runs_out(): void
    {
        $this->initiative->update(['starts_on' => now()->subMonth(), 'ends_on' => now()->subDays(3)]);

        $page = Livewire::actingAs($this->cashier)->test(Counter::class)
            ->assertSee(['نوع البيع', 'خبز الشتاء'])
            ->set('initiativeId', (string) $this->initiative->id)
            ->set('quantity', '10')
            ->assertSee('25.00')
            ->assertDontSee('65.00')
            ->call('save')->assertHasNoErrors()
            // The next customer is a usual one again, and nothing is left to choose.
            ->assertSet('initiativeId', '')
            ->assertDontSee('نوع البيع');

        $this->assertSame('25.00', Invoice::query()->sole()->total);

        // Its bread ran out while another screen still had it chosen.
        $page->set('initiativeId', (string) $this->initiative->id)->set('quantity', '1')->call('save')->assertHasErrors('quantity');
    }

    public function test_the_screen_hides_the_discount_and_drops_one_already_typed(): void
    {
        Shift::factory()->for($this->owner)->create();

        Livewire::actingAs($this->owner)->test(Counter::class)
            ->set('discounting', true)->set('discount', '1')->set('discountReason', 'زبون دائم')
            ->set('initiativeId', (string) $this->initiative->id)
            ->assertDontSee('خصم')
            ->set('quantity', '2')->call('save')->assertHasNoErrors();

        $this->assertSame('5.00', Invoice::query()->sole()->total);
    }

    public function test_the_database_keeps_whose_bread_it_was(): void
    {
        Shift::factory()->for($this->owner)->create();
        $invoice = $this->sell('1');

        $this->expectException(QueryException::class);
        DB::table('invoices')->where('id', $invoice->id)->update(['initiative_id' => null]);
    }

    private function sellTo(string $personId, string $quantity): Invoice
    {
        return $this->sales->sellDirect($this->owner, (string) Str::uuid(), $quantity, PaymentMethod::Cash, initiative: $this->initiative, personId: $personId);
    }

    public function test_one_person_buys_up_to_the_days_limit(): void
    {
        $shift = Shift::factory()->for($this->owner)->create();
        $this->initiative->update(['per_person_limit_kg' => '3']);

        $first = $this->sellTo('١٢٣٤٥٦٧٨٢', '2');

        foreach (['123456782' => 'بقي لصاحب هذه الهوية اليوم 1 كغ', '123456783' => 'غير صحيح', '' => 'اكتب رقم هوية', '000000000' => 'غير صحيح'] as $id => $message) {
            try {
                $this->sellTo((string) $id, '1.5');
                $this->fail("Sold to [{$id}].");
            } catch (ValidationException $exception) {
                $this->assertStringContainsString($message, $exception->errors()['personId'][0]);
            }
        }

        $this->sellTo('123456782', '1');
        $this->sellTo('987654324', '3');
        $this->assertSame(3, Invoice::count());

        // A cancelled sale gives its share back; the next day starts again.
        app(CancellationService::class)->cancel($first, $this->owner, 'وزن خاطئ', refundMethod: PaymentMethod::Cash, refundShift: $shift);
        $this->sellTo('123456782', '2');
        $this->travel(1)->days();
        $this->assertNotSame(SubsidizedClaim::query()->latest('id')->value('id_hash'), SubsidizedClaim::hash($this->initiative, '123456782'));
    }

    public function test_the_id_number_is_stored_nowhere_and_its_hash_for_a_week(): void
    {
        Shift::factory()->for($this->owner)->create();
        $this->initiative->update(['per_person_limit_kg' => '3']);
        $this->sellTo('123456782', '1');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', SubsidizedClaim::query()->sole()->id_hash);
        $this->assertStringNotContainsString('123456782', (string) json_encode([
            DB::table('invoices')->get(), DB::table('invoice_items')->get(), DB::table('payments')->get(), DB::table('activity_log')->get(),
        ]));

        $this->travel(6)->days();
        $this->artisan('model:prune', ['--model' => [SubsidizedClaim::class]]);
        $this->assertSame(1, SubsidizedClaim::count());

        $this->travel(2)->days();
        $this->artisan('model:prune', ['--model' => [SubsidizedClaim::class]]);
        $this->assertSame(0, SubsidizedClaim::count());
    }

    public function test_the_screen_asks_for_an_id_only_when_there_is_a_limit(): void
    {
        Shift::factory()->for($this->owner)->create();
        $page = fn () => Livewire::actingAs($this->owner)->test(Counter::class)->set('initiativeId', (string) $this->initiative->id);

        $page()->assertDontSee('رقم هوية الزبون');
        $this->initiative->update(['per_person_limit_kg' => '3']);

        $page()->assertSee(['رقم هوية الزبون', 'الحد 3 كغ'])
            ->set('quantity', '2')->call('save')->assertHasErrors('personId')
            ->set('personId', '123456782')->call('save')->assertHasNoErrors()
            ->assertSet('personId', '');
    }
}
