<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\QualityRating;
use App\Livewire\Production\Day;
use App\Livewire\Production\Record;
use App\Livewire\Production\Verify;
use App\Models\Initiative;
use App\Models\InitiativeReceipt;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\FlourService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReceiptService;
use App\Services\ProductionService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InitiativeBakingTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private User $baker;

    private User $monitor;

    private Initiative $initiative;

    private InitiativeReceipt $receipt;

    private InitiativeBalanceService $balances;

    private ProductionService $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $this->initiative = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $this->balances = app(InitiativeBalanceService::class);
        $this->production = app(ProductionService::class);

        $this->receipt = app(InitiativeReceiptService::class)->receive($this->accountant, $this->initiative, Material::flour(), '100', (string) Str::uuid());
    }

    private function bake(string $flour, string $bread, ?Initiative $initiative): ProductionBatch
    {
        return $this->production->record($this->baker, Product::query()->sole(), $flour, $bread, '', [], (string) Str::uuid(), $initiative);
    }

    private function assertBalances(string $flour, string $bread): void
    {
        $this->assertSame([$flour, $bread], [$this->balances->flourOf($this->initiative), $this->balances->breadOf($this->initiative)]);
    }

    public function test_a_batch_turns_the_initiatives_flour_into_its_bread_at_once(): void
    {
        $batch = $this->bake('60', '58.5', $this->initiative);

        $this->assertBalances('40.000', '58.500');
        $this->assertSame('40.000', app(StockService::class)->balance(Material::flour()));
        $this->assertSame('0.000', app(FlourService::class)->flourHeld()['bakery']);

        $this->production->verify($this->monitor, $batch, QualityRating::Good);
        $this->assertBalances('40.000', '58.500');
    }

    public function test_the_bakerys_own_baking_touches_neither_balance(): void
    {
        $this->bake('30', '30', null);

        $this->assertBalances('100.000', '0.000');
        $this->assertSame('-30.000', app(FlourService::class)->flourHeld()['bakery']);
    }

    public function test_it_never_uses_more_than_is_left_of_the_initiatives_flour(): void
    {
        $this->bake('70', '70', $this->initiative);

        // Another sponsor's flour in the store does not help.
        app(InitiativeReceiptService::class)->receive($this->accountant, Initiative::factory()->create(), Material::flour(), '500', (string) Str::uuid());

        try {
            $this->bake('30.001', '30', $this->initiative);
            $this->fail('Baked more than was left.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('30 كغ فقط', $exception->errors()['flour_kg'][0]);
        }

        $this->bake('30', '30', $this->initiative);
        $this->assertBalances('0.000', '100.000');
        $this->assertSame(2, ProductionBatch::count());
    }

    public function test_a_rejected_or_withdrawn_batch_gives_both_back(): void
    {
        $this->production->reject($this->monitor, $this->bake('40', '40', $this->initiative), 'الوزن غير صحيح');
        $this->production->cancel($this->baker, $this->bake('20', '20', $this->initiative), 'كُتب الوزن خطأ');

        $this->assertBalances('100.000', '0.000');
    }

    public function test_flour_already_baked_cannot_be_cancelled_as_a_receipt(): void
    {
        $this->bake('10', '10', $this->initiative);

        // The store holds plenty of someone else's flour.
        app(InitiativeReceiptService::class)->receive($this->accountant, Initiative::factory()->create(), Material::flour(), '500', (string) Str::uuid());

        $this->expectException(ValidationException::class);
        app(InitiativeReceiptService::class)->cancel($this->accountant, $this->receipt, 'سُجّل بالخطأ');
    }

    public function test_the_database_keeps_whose_flour_it_was(): void
    {
        $batch = $this->bake('10', '10', $this->initiative);

        $this->expectException(QueryException::class);
        DB::table('production_batches')->where('id', $batch->id)->update(['initiative_id' => null]);
    }

    public function test_the_baker_chooses_the_flour_and_the_others_see_it(): void
    {
        $page = Livewire::actingAs($this->baker)->test(Record::class)
            ->assertSee(['مصدر الطحين', 'خبز الشتاء (بقي 100 كغ)'])
            ->set('initiativeId', (string) $this->initiative->id)
            ->set('flourKg', '120')->set('breadKg', '120')
            ->call('save')->assertHasErrors('flourKg')
            ->set('flourKg', '100')->set('breadKg', '100')
            ->set('initiativeId', '99999')->call('save')->assertHasErrors('initiativeId')
            ->set('initiativeId', (string) $this->initiative->id)->call('save')->assertHasNoErrors()
            // The next batch is the bakery's again, and with no flour left there is nothing to choose.
            ->assertSet('initiativeId', '')
            ->assertDontSee('مصدر الطحين');

        $this->assertTrue(ProductionBatch::query()->sole()->initiative->is($this->initiative));
        $page->assertSee('خبز الشتاء');
        Livewire::actingAs($this->monitor)->test(Verify::class)->assertSee('طحين مبادرة خبز الشتاء');
        Livewire::actingAs($this->monitor)->test(Day::class)->assertSee('خبز الشتاء');
    }
}
