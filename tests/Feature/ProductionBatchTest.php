<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\ProductionBatchStatus;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Materials\Index;
use App\Models\Activity;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\ProductionService;
use App\Services\SettingsService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ProductionBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $baker;

    private Product $bread;

    private Material $yeast;

    private Material $salt;

    private ProductionService $production;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->baker = User::factory()->create(['name' => 'مسؤول الإنتاج'])->assignRole(DefaultRole::ProductionManager);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->bread = Product::query()->where('name', 'خبز بلدي')->sole();   // created with the products table
        $materials = app(MaterialService::class);
        $this->yeast = $materials->create($owner, 'خميرة', 'kg', '0');
        $this->salt = $materials->create($owner, 'ملح', 'kg', '0');
        $this->production = app(ProductionService::class);
        $this->stock = app(StockService::class);

        foreach ([[Material::flour(), '500'], [$this->yeast, '10'], [$this->salt, '20']] as [$material, $quantity]) {
            $this->stock->record($material, StockDirection::In, $quantity, StockMovementType::Purchase, $owner);
        }
    }

    /**
     * @param  list<array{material_id: int|string, quantity: string}>|null  $materials
     */
    private function bake(string $flour = '50', string $bread = '47', string $waste = '1.5', ?array $materials = null, ?string $token = null): ProductionBatch
    {
        return $this->production->record(
            $this->baker,
            $this->bread,
            $flour,
            $bread,
            $waste,
            $materials ?? [
                ['material_id' => $this->yeast->id, 'quantity' => '0.5'],
                ['material_id' => $this->salt->id, 'quantity' => '٠٫٧٥'],
            ],
            $token ?? (string) Str::uuid(),
        );
    }

    public function test_a_batch_is_recorded_and_takes_its_flour_and_materials_out_of_stock(): void
    {
        $batch = $this->bake();

        $this->assertSame(ProductionBatchStatus::Pending, $batch->status);
        $this->assertSame('50.000', $batch->flour_kg);
        $this->assertSame('47.000', $batch->bread_kg);
        $this->assertSame('1.500', $batch->waste_kg);
        $this->assertSame('1.000', $batch->bread_ratio);
        $this->assertSame(2, $batch->materials()->count());

        $this->assertSame('450.000', $this->stock->balance(Material::flour()));
        $this->assertSame('9.500', $this->stock->balance($this->yeast));
        $this->assertSame('19.250', $this->stock->balance($this->salt));

        $movement = StockMovement::query()->where('material_id', Material::flour()->id)->where('type', StockMovementType::Production)->sole();
        $this->assertTrue($movement->source->is($batch));
        $this->assertSame("دفعة الإنتاج #{$batch->id}", $movement->sourceLabel());

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::ProductionRecorded->value)->sole());
        $this->assertSame('47 كغ', collect($entry->changes())->keyBy('label')['الخبز الناتج']['new']);
    }

    public function test_expected_bread_and_unexplained_loss_follow_the_ratio_of_the_moment(): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, SettingKey::FlourToBreadRatio->value => '1.3'], User::factory()->create()->assignRole(DefaultRole::Owner));

        // 50 kg of flour should give 65 kg of bread: 60 good + 2 spoiled leaves 3 unexplained.
        $batch = $this->bake('50', '60', '2');

        $this->assertSame('1.300', $batch->bread_ratio);
        $this->assertSame('65.000', $batch->expectedBread());
        $this->assertSame('3.000', $batch->unexplainedLoss());
    }

    public function test_baking_may_take_stock_below_zero_and_nothing_else_may(): void
    {
        $this->bake('600', '590', '0', []);   // only 500 kg recorded

        $this->assertSame('-100.000', $this->stock->balance(Material::flour()));

        // A write-off still may not.
        $this->expectException(ValidationException::class);
        $this->stock->writeOff($this->yeast, User::factory()->create()->assignRole(DefaultRole::Accountant), '11', 'انسكب');
    }

    public function test_the_stock_screen_flags_a_negative_balance(): void
    {
        $this->bake('600', '590', '0', []);

        Livewire::actingAs(User::factory()->create()->assignRole(DefaultRole::Accountant))->test(Index::class)
            ->assertSee(['رصيد سالب (', 'سجّل المشتريات الناقصة', '-100']);
    }

    public function test_bad_input_leaves_nothing_behind(): void
    {
        $cases = [
            'flour_kg' => fn () => $this->bake('0'),
            'bread_kg' => fn () => $this->bake('50', '-1'),
            'waste_kg' => fn () => $this->bake('50', '47', 'abc'),
            'materials.0.material_id' => fn () => $this->bake(materials: [['material_id' => Material::flour()->id, 'quantity' => '1']]),
            'materials.1.material_id' => fn () => $this->bake(materials: [['material_id' => $this->yeast->id, 'quantity' => '1'], ['material_id' => (string) $this->yeast->id, 'quantity' => '2']]),
            'materials.0.quantity' => fn () => $this->bake(materials: [['material_id' => $this->yeast->id, 'quantity' => '0']]),
        ];

        foreach ($cases as $field => $attempt) {
            try {
                $attempt();
                $this->fail("Accepted a batch that should fail on {$field}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertSame(0, ProductionBatch::count());
        $this->assertSame('500.000', $this->stock->balance(Material::flour()));
    }

    public function test_empty_material_lines_are_skipped(): void
    {
        $batch = $this->bake(materials: [['material_id' => '', 'quantity' => ''], ['material_id' => $this->yeast->id, 'quantity' => '0.5']]);

        $this->assertSame(1, $batch->materials()->count());
    }

    public function test_the_same_request_twice_bakes_once(): void
    {
        $token = (string) Str::uuid();

        $this->assertTrue($this->bake(token: $token)->is($this->bake(token: $token)));
        $this->assertSame('450.000', $this->stock->balance(Material::flour()));
    }

    public function test_only_whoever_records_production_does_it(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->production->record(User::factory()->create()->assignRole(DefaultRole::Cashier), $this->bread, '50', '47', '0', [], (string) Str::uuid());
    }

    public function test_a_recorded_batch_is_never_rewritten_or_deleted(): void
    {
        $batch = $this->bake();

        foreach ([fn () => $batch->update(['bread_kg' => '50']), fn () => $batch->delete(), fn () => $batch->materials()->first()->delete()] as $change) {
            try {
                $change();
                $this->fail('A batch changed through its model.');
            } catch (LogicException) {
            }
        }

        $database = [
            fn () => DB::table('production_batches')->where('id', $batch->id)->update(['flour_kg' => '1']),
            fn () => DB::table('production_batches')->where('id', $batch->id)->delete(),
            fn () => DB::table('production_batch_materials')->where('production_batch_id', $batch->id)->update(['quantity' => '9']),
            fn () => DB::table('production_batches')->where('id', $batch->id)->update(['status' => 'verified']),   // decided without who and when
        ];

        foreach ($database as $change) {
            try {
                $change();
                $this->fail('The database let a batch change.');
            } catch (QueryException) {
            }
        }

        $this->assertSame('47.000', $batch->fresh()->bread_kg);
    }
}
