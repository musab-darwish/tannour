<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Livewire\Reports\Production;
use App\Models\Initiative;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\ProductionReportService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The production and waste report: batches by the working day they were
 * baked, three losses apart, and the daily bread counts' differences with
 * shortages and excesses never netted against each other.
 */
class ProductionReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Product $bread;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->bread = Product::query()->orderBy('id')->firstOrFail();
    }

    private function batch(string $at, string $flour, string $bread, string $waste, array $attributes = []): ProductionBatch
    {
        return ProductionBatch::factory()->create([
            'product_id' => $this->bread->id,
            'produced_at' => $at,
            'flour_kg' => $flour,
            'bread_kg' => $bread,
            'waste_kg' => $waste,
            'bread_ratio' => '1.000',
            ...$attributes,
        ]);
    }

    /** A daily count off by $difference (actual − expected), with bread spoiled on the shelf. */
    private function breadCount(string $day, string $difference, string $shelf = '0', ?Product $product = null): ProductCount
    {
        $opening = '20.000';
        $expected = bcsub($opening, $shelf, 3);

        return ProductCount::factory()->create([
            'product_id' => ($product ?? $this->bread)->id,
            'work_day' => $day,
            'counted_at' => $day.' 21:00',
            'is_opening' => false,
            'opening_kg' => $opening,
            'waste_kg' => $shelf,
            'waste_reason' => bccomp($shelf, '0', 3) > 0 ? 'بائت' : null,
            'expected_kg' => $expected,
            'actual_kg' => bcadd($expected, $difference, 3),
            'difference_kg' => $difference,
        ]);
    }

    private function report(string $from, string $to): array
    {
        return app(ProductionReportService::class)->report($this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_batches_add_up_by_bread_with_the_three_losses_apart(): void
    {
        $this->batch('2026-11-18 05:00', '50', '46', '1', ['status' => ProductionBatchStatus::Verified, 'quality' => QualityRating::Good, 'decided_at' => now(), 'decided_by' => $this->owner->id]);
        // 2 am on the 19th still belongs to the 18th, and waiting batches count.
        $this->batch('2026-11-19 02:00', '25', '24.5', '0', ['bread_ratio' => '1.050']);
        // Neither rejected nor cancelled ones count: their stock went back.
        $this->batch('2026-11-18 06:00', '80', '80', '0', ['status' => ProductionBatchStatus::Rejected, 'decided_at' => now(), 'decided_by' => $this->owner->id, 'decision_note' => 'وزن خاطئ']);
        $this->batch('2026-11-18 03:00', '40', '40', '0');

        $this->breadCount('2026-11-18', '-1.5', '2');

        $report = $this->report('2026-11-18', '2026-11-18');

        // Expected 50 + 26.25; good 70.5; oven 1; unexplained 76.25 − 70.5 − 1.
        $this->assertSame(
            ['name' => 'خبز بلدي', 'batches' => 2, 'flour' => '75.000', 'expected' => '76.250', 'bread' => '70.500', 'waste' => '1.000', 'loss' => '4.750', 'loss_percent' => '6.2'],
            $report['products'][0],
        );
        $this->assertSame(['oven' => '1.000', 'unexplained' => '4.750', 'shelf' => '2.000', 'total' => '7.750', 'percent' => '10.2'], $report['losses']);
        $this->assertSame(['pending' => 1, 'verified' => 1, 'rejected' => 1, 'cancelled' => 0], $report['statuses']);
        $this->assertSame(['good' => 1, 'acceptable' => 0, 'bad' => 0], $report['quality']);
        $this->assertSame([], $report['daily']);
    }

    public function test_flour_is_split_by_whose_it_was_and_materials_are_summed(): void
    {
        $initiative = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $yeast = Material::factory()->create(['name' => 'خميرة']);

        $own = $this->batch('2026-11-18 05:00', '50', '49', '0');
        $theirs = $this->batch('2026-11-18 06:00', '30', '29', '0', ['initiative_id' => $initiative->id]);
        $own->materials()->create(['material_id' => $yeast->id, 'quantity' => '0.500']);
        $theirs->materials()->create(['material_id' => $yeast->id, 'quantity' => '0.300']);

        $report = $this->report('2026-11-18', '2026-11-18');

        $this->assertSame([
            ['name' => 'طحين المخبز', 'flour' => '50.000', 'bread' => '49.000'],
            ['name' => 'مبادرة: خبز الشتاء', 'flour' => '30.000', 'bread' => '29.000'],
        ], $report['sources']);
        $this->assertSame([['name' => 'خميرة', 'unit' => $yeast->unit, 'quantity' => '0.800']], $report['materials']);
    }

    public function test_a_shortage_and_an_excess_are_kept_apart_not_netted(): void
    {
        ProductCount::factory()->create(['product_id' => $this->bread->id, 'work_day' => '2026-11-14', 'counted_at' => '2026-11-14 21:00']);
        $this->breadCount('2026-11-15', '-10');
        $this->breadCount('2026-11-16', '10', '1');
        $this->breadCount('2026-11-17', '1.5');

        $report = $this->report('2026-11-14', '2026-11-18');

        $this->assertSame(['count' => 3, 'short' => '10.000', 'over' => '11.500', 'shelf' => '1.000', 'over_limit' => 2, 'limit' => '2.000'], $report['counted']);
        $this->assertCount(4, $report['counts'], 'the opening count is listed, though it compares nothing');

        $this->assertSame(
            [['2026-11-14', null, true], ['2026-11-15', '-10.000', false], ['2026-11-16', '10.000', false], ['2026-11-17', '1.500', false], ['2026-11-18', null, false]],
            array_map(fn (array $day): array => [$day['day']->toDateString(), $day['difference'], $day['opened']], $report['daily']),
        );
    }

    public function test_the_screen_and_its_print_page_show_the_report(): void
    {
        $this->batch('2026-11-18 05:00', '50', '46', '1');
        $this->breadCount('2026-11-18', '-3');

        Livewire::actingAs($this->owner)->test(Production::class)
            ->assertSee('الهدر بأنواعه')
            ->assertSee('خبز بلدي')
            ->assertSee('دفعة واحدة بانتظار تأكيد المراقب')
            ->assertSee('فوق الحد')
            ->assertSeeHtml('aria-current="page"');

        $this->actingAs($this->owner)
            ->get(route('reports.production.print', ['from' => '2026-11-18', 'to' => '2026-11-18']))
            ->assertOk()
            ->assertSee('تقرير الإنتاج والهدر')
            ->assertSee('(فوق الحد)');
    }

    public function test_only_who_may_see_reports_gets_it(): void
    {
        $manager = User::factory()->create()->assignRole(DefaultRole::ProductionManager);

        $this->actingAs($manager)->get(route('reports.production'))->assertForbidden();
        $this->actingAs($manager)->get(route('reports.production.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(ProductionReportService::class)->report($manager, ReportPeriod::fromInput(null, null));
    }
}
