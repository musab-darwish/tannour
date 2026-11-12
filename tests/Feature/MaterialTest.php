<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Livewire\Materials\Index;
use App\Models\Activity;
use App\Models\Material;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class MaterialTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private User $cashier;

    private MaterialService $materials;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->materials = app(MaterialService::class);
        $this->stock = app(StockService::class);
    }

    public function test_whoever_manages_purchases_adds_a_material_and_it_is_logged(): void
    {
        $material = $this->materials->create($this->accountant, '  خميرة   فورية ', 'kg', '٢٫٥');

        $this->assertSame('خميرة فورية', $material->name);
        $this->assertSame(Unit::Kilogram, $material->unit);
        $this->assertSame('2.500', $material->fresh()->min_stock);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::MaterialCreated->value)->sole());
        $this->assertSame('خميرة فورية', $entry->subjectName());
        $this->assertSame('كيلو', collect($entry->changes())->keyBy('label')['الوحدة']['new']);
    }

    public function test_names_are_unique_however_they_are_spaced(): void
    {
        $this->materials->create($this->accountant, 'ملح', 'kg', '0');

        $this->expectException(ValidationException::class);
        $this->materials->create($this->accountant, ' ملح ', 'kg', '0');
    }

    public function test_bad_input_is_refused(): void
    {
        foreach ([['م', 'kg', '0'], ['زيت', 'gallon', '0'], ['زيت', 'l', '-1'], ['زيت', 'l', '1.2345']] as [$name, $unit, $min]) {
            try {
                $this->materials->create($this->accountant, $name, $unit, $min);
                $this->fail("Accepted {$name} / {$unit} / {$min}.");
            } catch (ValidationException) {
            }
        }

        $this->assertSame(1, Material::count());   // flour only
    }

    public function test_a_cashier_sees_the_stock_but_does_not_change_its_list(): void
    {
        $this->actingAs($this->cashier)->get(route('materials.index'))->assertOk()->assertDontSee('مادة جديدة');

        $this->expectException(AuthorizationException::class);
        $this->materials->create($this->cashier, 'سكر', 'kg', '0');
    }

    public function test_the_stock_is_hidden_from_who_has_nothing_to_do_with_it(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))
            ->get(route('materials.index'))
            ->assertForbidden();
    }

    public function test_a_unit_is_fixed_once_the_material_moved(): void
    {
        $fuel = $this->materials->create($this->accountant, 'سولار', 'kg', '0');

        // Nothing moved yet: a wrong unit is corrected.
        $fuel = $this->materials->update($this->accountant, $fuel, 'سولار', 'l', '20');
        $this->assertSame(Unit::Liter, $fuel->unit);

        $this->stock->record($fuel, StockDirection::In, '100', StockMovementType::FlourDeposit, $this->accountant);

        try {
            $this->materials->update($this->accountant, $fuel, 'سولار', 'kg', '20');
            $this->fail('A unit changed after the material moved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('unit', $exception->errors());
        }

        // Its name and minimum still change.
        $this->assertSame('30.000', $this->materials->update($this->accountant, $fuel, 'سولار للفرن', 'l', '30')->fresh()->min_stock);
    }

    public function test_flour_keeps_its_unit_and_stays_on(): void
    {
        $flour = Material::flour();

        foreach ([fn () => $this->materials->update($this->accountant, $flour, 'طحين', 'bag', '0'), fn () => $this->materials->setActive($this->accountant, $flour, false)] as $change) {
            try {
                $change();
                $this->fail('Flour was changed in a way the system cannot follow.');
            } catch (ValidationException) {
            }
        }

        $this->assertTrue($flour->fresh()->is_active);
        $this->assertSame(Unit::Kilogram, $flour->fresh()->unit);
    }

    public function test_a_material_is_switched_off_never_deleted(): void
    {
        $sugar = $this->materials->create($this->accountant, 'سكر', 'kg', '0');

        $this->materials->setActive($this->accountant, $sugar, false);
        $this->assertFalse($sugar->fresh()->is_active);
        $this->assertSame(1, Activity::where('description', ActivityDescription::MaterialUpdated->value)->count());

        $this->expectException(LogicException::class);
        $sugar->delete();
    }

    public function test_all_balances_come_from_one_query_and_match_each_balance(): void
    {
        $salt = $this->materials->create($this->accountant, 'ملح', 'kg', '0');
        $flour = Material::flour();

        $this->stock->record($flour, StockDirection::In, '50', StockMovementType::FlourDeposit, $this->accountant);
        $this->stock->record($flour, StockDirection::Out, '12.5', StockMovementType::FlourDepositReturn, $this->accountant);
        $this->stock->record($salt, StockDirection::In, '3', StockMovementType::FlourDeposit, $this->accountant);

        $balances = $this->stock->balances();

        $this->assertSame('37.500', $balances[$flour->id]);
        $this->assertSame($this->stock->balance($salt), $balances[$salt->id]);
    }

    public function test_the_screen_flags_what_fell_below_its_minimum(): void
    {
        $yeast = $this->materials->create($this->accountant, 'خميرة', 'kg', '5');
        $this->stock->record($yeast, StockDirection::In, '2', StockMovementType::FlourDeposit, $this->accountant);
        $this->materials->create($this->accountant, 'أكياس', 'piece', '0');

        // Flour's minimum is the "أقل كمية طحين" setting (100 kg); the store holds none.
        Livewire::actingAs($this->accountant)->test(Index::class)
            ->assertSee('تحت الحد الأدنى (')
            ->assertSeeInOrder(['طحين', 'تحت الحد', 'أكياس', 'متوفرة', 'خميرة', 'تحت الحد']);
    }

    public function test_the_screen_adds_and_edits_with_errors_on_their_own_fields(): void
    {
        Livewire::actingAs($this->accountant)->test(Index::class)
            ->set('newName', 'م')
            ->call('add')
            ->assertHasErrors('newName')
            ->set('newName', 'زيت')
            ->set('newUnit', 'l')
            ->call('add')
            ->assertHasNoErrors()
            ->assertSee('زيت');

        $oil = Material::query()->where('name', 'زيت')->sole();

        Livewire::actingAs($this->accountant)->test(Index::class)
            ->call('startEditing', $oil->id)
            ->set('editingMinStock', 'abc')
            ->call('saveEdit')
            ->assertHasErrors('editingMinStock')
            ->set('editingMinStock', '4')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $this->assertSame('4.000', $oil->fresh()->min_stock);
    }

    public function test_the_screen_refuses_switching_flour_off_with_a_message(): void
    {
        Livewire::actingAs($this->accountant)->test(Index::class)
            ->call('setActive', Material::flour()->id, false)
            ->assertDispatched('toast');

        $this->assertTrue(Material::flour()->is_active);
    }
}
