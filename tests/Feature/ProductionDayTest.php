<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Production\Day;
use App\Livewire\Production\Record;
use App\Livewire\Production\Verify;
use App\Livewire\Settings\Index as SettingsIndex;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\ProductionService;
use App\Services\SettingsService;
use App\Services\StockService;
use App\Support\WorkDay;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Part 5.5: the working day (it starts at a set hour, 4 am by default,
 * not at midnight) and the screen of one day's production.
 */
class ProductionDayTest extends TestCase
{
    use RefreshDatabase;

    private User $baker;

    private User $monitor;

    private User $owner;

    private Material $yeast;

    private ProductionService $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->baker = User::factory()->create(['name' => 'أبو سامي'])->assignRole(DefaultRole::ProductionManager);
        $this->monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->yeast = app(MaterialService::class)->create($this->owner, 'خميرة', 'kg', '0');
        $this->production = app(ProductionService::class);

        $stock = app(StockService::class);
        $stock->record(Material::flour(), StockDirection::In, '1000', StockMovementType::Purchase, $this->owner);
        $stock->record($this->yeast, StockDirection::In, '20', StockMovementType::Purchase, $this->owner);

        // Wednesday 18 November 2026, 10:00 in Gaza: the working day of the 18th.
        $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Asia/Gaza'));
    }

    private function bakeAt(string $moment, string $flour, string $bread, string $waste = '0', string $yeast = '0.5'): ProductionBatch
    {
        $this->travelTo(Carbon::parse($moment, 'Asia/Gaza'));

        $batch = $this->production->record(
            $this->baker,
            Product::query()->where('name', 'خبز بلدي')->sole(),
            $flour,
            $bread,
            $waste,
            [['material_id' => $this->yeast->id, 'quantity' => $yeast]],
            (string) Str::uuid(),
        );

        $this->travelTo(Carbon::parse('2026-11-18 10:00', 'Asia/Gaza'));

        return $batch;
    }

    private function setStartHour(string $hour): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, SettingKey::WorkDayStartHour->value => $hour], $this->owner);
    }

    public function test_the_working_day_starts_at_four_in_the_morning_by_default(): void
    {
        $this->assertSame('2026-11-17', WorkDay::of(Carbon::parse('2026-11-18 03:59', 'Asia/Gaza'))->toDateString());
        $this->assertSame('2026-11-18', WorkDay::of(Carbon::parse('2026-11-18 04:00', 'Asia/Gaza'))->toDateString());
        $this->assertSame('2026-11-18', WorkDay::of(Carbon::parse('2026-11-18 23:59', 'Asia/Gaza'))->toDateString());
        $this->assertSame('2026-11-18', WorkDay::today()->toDateString());

        $day = Carbon::parse('2026-11-18', 'Asia/Gaza');
        $this->assertSame('2026-11-18 04:00', WorkDay::start($day)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-19 04:00', WorkDay::end($day)->format('Y-m-d H:i'));

        // A moment given in UTC still counts by the bakery's clock: 01:30 UTC is 03:30 in Gaza.
        $this->assertSame('2026-11-17', WorkDay::of(Carbon::parse('2026-11-18 01:30', 'UTC'))->toDateString());
    }

    public function test_the_start_hour_is_a_setting(): void
    {
        $this->setStartHour('0');
        $this->assertSame('2026-11-18', WorkDay::of(Carbon::parse('2026-11-18 00:30', 'Asia/Gaza'))->toDateString());

        $this->setStartHour('6');
        $this->assertSame('2026-11-17', WorkDay::of(Carbon::parse('2026-11-18 05:59', 'Asia/Gaza'))->toDateString());
        $this->assertSame('2026-11-18 06:00', WorkDay::start(Carbon::parse('2026-11-18', 'Asia/Gaza'))->format('Y-m-d H:i'));

        $this->actingAs($this->owner);

        Livewire::test(SettingsIndex::class)
            ->set('values.work_day_start_hour', '13')
            ->call('save')
            ->assertHasErrors('values.work_day_start_hour')
            ->set('values.work_day_start_hour', '5')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(5, WorkDay::startHour());
    }

    public function test_a_day_gathers_its_batches_by_the_working_day_and_counts_only_what_stands(): void
    {
        $this->bakeAt('2026-11-18 03:59', '30', '29');   // the night before: the 17th
        $first = $this->bakeAt('2026-11-18 04:00', '50', '47', '1.5');   // expected 50: 1.5 unexplained
        $second = $this->bakeAt('2026-11-18 23:30', '40', '35.5', '0.8', '0.4');   // expected 40: 3.7 unexplained
        $third = $this->bakeAt('2026-11-19 03:00', '20', '19', '0');   // after midnight, still the 18th: 1 unexplained
        $rejected = $this->bakeAt('2026-11-18 12:00', '100', '10');   // rejected: not counted

        $this->production->verify($this->monitor, $first, QualityRating::Good);
        $this->production->verify($this->monitor, $second, QualityRating::Bad, 'محروق من الأسفل');
        $this->production->reject($this->monitor, $rejected, 'الأوزان غير صحيحة');

        $this->actingAs($this->monitor);

        Livewire::withQueryParams(['date' => '2026-11-18'])
            ->test(Day::class)
            ->assertViewHas('batches', fn ($batches): bool => $batches->pluck('id')->all() === [$first->id, $rejected->id, $second->id, $third->id])
            ->assertViewHas('pending', 1)
            ->assertViewHas('products', fn ($products): bool => $products->count() === 1 && $products->first() === [
                'name' => 'خبز بلدي',
                'batches' => 3,
                'flour' => '110.000',
                'bread' => '101.500',
                'waste' => '2.300',
                'expected' => '110.000',
                'loss' => '6.200',
                'loss_percent' => '5.6',
            ])
            ->assertViewHas('materials', fn ($materials): bool => $materials->count() === 1 && $materials->first()['quantity'] === '1.400')
            ->assertViewHas('quality', fn ($quality): bool => $quality->pluck('count')->all() === [1, 0, 1])
            ->assertSee('دفعة بانتظار التأكيد')
            ->assertSee('محروق من الأسفل')
            ->assertSee('المرفوضة والملغاة لا تدخل المجاميع');
    }

    public function test_the_day_comes_from_the_address_bar_and_is_checked(): void
    {
        $this->bakeAt('2026-11-17 09:00', '25', '24');
        $this->actingAs($this->baker);

        foreach (['', 'tomorrow', '2026-02-30', '2026-11-19', '2026-11-18<script>'] as $date) {
            Livewire::withQueryParams(['date' => $date])
                ->test(Day::class)
                ->assertSet('date', '')
                ->assertViewHas('day', fn ($day): bool => $day->toDateString() === '2026-11-18')
                ->assertViewHas('isToday', true);
        }

        Livewire::withQueryParams([])
            ->test(Day::class)
            ->assertSee('لا دفعات إنتاج في هذا اليوم')
            ->call('nextDay')   // no going past the current working day
            ->assertSet('date', '')
            ->call('previousDay')
            ->assertSet('date', '2026-11-17')
            ->assertSee('أبو سامي')
            ->assertViewHas('isToday', false)
            ->call('nextDay')
            ->assertSet('date', '2026-11-18');
    }

    public function test_the_production_lists_of_today_follow_the_working_day(): void
    {
        // Decided at 23:00 on the 17th, looked at 03:00 on the 18th: still the 17th's working day.
        $batch = $this->bakeAt('2026-11-17 22:00', '50', '48');
        $this->travelTo(Carbon::parse('2026-11-17 23:00', 'Asia/Gaza'));
        $this->production->verify($this->monitor, $batch, QualityRating::Good);
        $this->travelTo(Carbon::parse('2026-11-18 03:00', 'Asia/Gaza'));

        $this->actingAs($this->monitor);
        Livewire::test(Verify::class)->assertSee('قُرّرت اليوم');

        $this->actingAs($this->baker);
        Livewire::test(Record::class)->assertSeeHtml("wire:key=\"batch-{$batch->id}\"");

        // At 04:00 a new working day starts, and both lists start empty.
        $this->travelTo(Carbon::parse('2026-11-18 04:00', 'Asia/Gaza'));

        $this->actingAs($this->monitor);
        Livewire::test(Verify::class)->assertDontSee('قُرّرت اليوم');

        $this->actingAs($this->baker);
        Livewire::test(Record::class)->assertDontSeeHtml("wire:key=\"batch-{$batch->id}\"");

        $this->assertSame(ProductionBatchStatus::Verified, $batch->fresh()->status);
    }

    public function test_the_day_is_for_whoever_records_or_verifies_production(): void
    {
        foreach ([$this->baker, $this->monitor, $this->owner] as $user) {
            $this->actingAs($user)->get(route('production.day'))->assertOk()->assertSee('إنتاج اليوم');
        }

        foreach ([DefaultRole::Cashier, DefaultRole::Accountant] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('production.day'))
                ->assertForbidden();
        }
    }
}
