<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Production\Record;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\ProductionService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ProductionRecordScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $baker;

    private Material $yeast;

    private Material $salt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $materials = app(MaterialService::class);
        $this->yeast = $materials->create($owner, 'خميرة', 'kg', '0');
        $this->salt = $materials->create($owner, 'ملح', 'kg', '0');
        app(StockService::class)->record(Material::flour(), StockDirection::In, '500', StockMovementType::Purchase, $owner);

        $this->actingAs($this->baker);
    }

    public function test_a_batch_is_recorded_with_the_expected_bread_and_the_loss_shown_while_typing(): void
    {
        Livewire::test(Record::class)
            ->set('flourKg', '٥٠')
            ->set('breadKg', '46')
            ->set('wasteKg', '1.5')
            ->assertSee(['50', '2.5'])   // expected 50 (× 1), unexplained 50 − 46 − 1.5
            ->set('materials.0.material_id', (string) $this->yeast->id)
            ->set('materials.0.quantity', '0.5')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('flourKg', '')
            ->assertSee(['دفعاتك اليوم', 'بانتظار التأكيد']);

        $batch = ProductionBatch::query()->sole();
        $this->assertSame('46.000', $batch->bread_kg);
        $this->assertSame(1, $batch->materials()->count());
        $this->assertSame('450.000', app(StockService::class)->balance(Material::flour()));
    }

    public function test_errors_land_on_their_fields(): void
    {
        Livewire::test(Record::class)
            ->call('save')
            ->assertHasErrors('flourKg')
            ->set('flourKg', '50')
            ->set('breadKg', 'abc')
            ->call('save')
            ->assertHasErrors('breadKg')
            ->set('breadKg', '48')
            ->set('materials.0.material_id', (string) Material::flour()->id)
            ->set('materials.0.quantity', '1')
            ->call('save')
            ->assertHasErrors('materials.0.material_id');

        $this->assertSame(0, ProductionBatch::count());
    }

    public function test_like_the_last_batch_fills_the_materials_in_proportion_to_the_flour(): void
    {
        $bread = Product::query()->sole();
        app(ProductionService::class)->record($this->baker, $bread, '50', '48', '0', [
            ['material_id' => $this->yeast->id, 'quantity' => '0.5'],
            ['material_id' => $this->salt->id, 'quantity' => '0.75'],
        ], (string) Str::uuid());

        Livewire::test(Record::class)
            ->call('likeLastBatch')
            ->assertHasErrors('flourKg')   // the flour first
            ->set('flourKg', '80')
            ->call('likeLastBatch')
            ->assertHasNoErrors()
            ->assertSet('materials', [
                ['material_id' => (string) $this->yeast->id, 'quantity' => '0.8'],
                ['material_id' => (string) $this->salt->id, 'quantity' => '1.2'],
            ]);
    }

    public function test_like_the_last_batch_says_when_there_is_none(): void
    {
        Livewire::test(Record::class)
            ->set('flourKg', '50')
            ->call('likeLastBatch')
            ->assertDispatched('toast')
            ->assertSet('materials', [['material_id' => '', 'quantity' => '']]);
    }

    public function test_material_lines_are_added_and_removed(): void
    {
        Livewire::test(Record::class)
            ->call('addMaterial')
            ->assertCount('materials', 2)
            ->call('removeMaterial', 0)
            ->call('removeMaterial', 0)
            ->assertCount('materials', 1);   // never below one, empty
    }

    public function test_the_screen_is_for_whoever_records_production(): void
    {
        $this->get(route('production.record'))->assertOk();

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))
            ->get(route('production.record'))
            ->assertForbidden();
    }
}
