<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InitiativeDistribution;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\Initiatives\Show;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeBreadService;
use App\Services\InitiativeReceiptService;
use App\Services\InitiativeReportService;
use App\Services\ProductionService;
use App\Services\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class InitiativeReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Initiative $initiative;

    /** Two days: 100 kg of flour and 30 of bread on the 1st; most of the bread leaves on the 2nd. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct(Product::query()->sole())->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        $this->initiative = Initiative::factory()->create(['name' => 'خبز الشتاء', 'distribution' => InitiativeDistribution::Mixed, 'subsidized_price' => '2.50']);

        $receipts = app(InitiativeReceiptService::class);
        $receipts->receive($this->owner, $this->initiative, Material::flour(), '100', $this->token());
        $receipts->receive($this->owner, $this->initiative, null, '1500', $this->token());
        $receipts->cancel($this->owner, $receipts->receive($this->owner, $this->initiative, Material::flour(), '7', $this->token()), 'سُجّل مرتين');
        app(ProductionService::class)->record($this->owner, Product::query()->sole(), '25', '30', '', [], $this->token(), $this->initiative);
        $this->give('4', 'لجنة المخيم');

        // 2 am on the 3rd is still the 2nd's working day.
        $this->travelTo('2026-12-03 02:00');
        $shift = Shift::factory()->for($this->owner)->create();
        $this->give('6', 'لجنة المخيم');
        $this->give('5', 'مدرسة الأمل');
        app(InitiativeBreadService::class)->spoil($this->owner, $this->initiative, '1', 'بائت', $this->token());
        $this->sell('4');
        app(CancellationService::class)->cancel($this->sell('2'), $this->owner, 'وزن خاطئ', refundMethod: PaymentMethod::Cash, refundShift: $shift);
        $this->travelTo('2026-12-04 10:00');
    }

    private function token(): string
    {
        return (string) Str::uuid();
    }

    private function give(string $kg, string $organization): void
    {
        app(InitiativeBreadService::class)->give($this->owner, $this->initiative, $kg, $organization, 'مخيم النور', 'أبو سامي', $this->token());
    }

    private function sell(string $kg): Invoice
    {
        return app(SaleService::class)->sellDirect($this->owner, $this->token(), $kg, PaymentMethod::Cash, initiative: $this->initiative);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $from = '', string $to = ''): array
    {
        $reports = app(InitiativeReportService::class);
        $period = $reports->period($from, $to);

        return $reports->report($this->initiative, $period['from'], $period['to']);
    }

    public function test_the_whole_initiative_adds_up_to_its_balances(): void
    {
        $report = $this->report();
        $balances = app(InitiativeBalanceService::class);

        $this->assertSame(
            ['received' => '100.000', 'used' => '25.000', 'baked' => '30.000', 'given' => '15.000', 'sold' => '4.000', 'spoiled' => '1.000'],
            $report['moved'],
        );
        $this->assertSame(['flour' => '75.000', 'bread' => '10.000'], $report['left']);
        $this->assertSame(['flour' => $balances->flourOf($this->initiative), 'bread' => $balances->breadOf($this->initiative)], $report['left']);
        $this->assertSame('10.00', $report['revenue']);
        $this->assertSame([['لجنة المخيم', '10.000'], ['مدرسة الأمل', '5.000']], $report['deliveries']->map(fn ($delivery): array => [$delivery->organization, $delivery->bread_kg])->all());
    }

    public function test_a_period_starts_from_what_was_left_before_it(): void
    {
        $first = $this->report('2026-12-01', '2026-12-01');
        $second = $this->report('2026-12-02', '2026-12-02');

        $this->assertSame(['flour' => '75.000', 'bread' => '26.000'], $first['left']);
        $this->assertSame($first['left'], $second['before']);
        $this->assertSame(['11.000', '0.000', '10.000'], [$second['moved']['given'], $second['moved']['baked'], $second['left']['bread']]);
        $this->assertCount(0, $second['receipts']);
        $this->assertSame('0.00', $this->report('2026-12-03')['revenue']);
    }

    public function test_the_period_is_read_as_untrusted(): void
    {
        $reports = app(InitiativeReportService::class);
        $days = fn (string $from, string $to): array => array_map(fn ($day) => $day?->toDateString(), array_values($reports->period($from, $to)));

        $this->assertSame([null, '2026-12-04'], $days('2026-02-30', '<script>'));
        $this->assertSame(['2026-12-01', '2026-12-03'], $days('2026-12-03', '٢٠٢٦-١٢-٠١'));
        $this->assertSame(['2026-12-04', '2026-12-04'], $days('2027-05-01', '2028-01-01'));
    }

    public function test_the_printed_report_names_places_and_never_people(): void
    {
        $this->actingAs($this->owner)
            ->get(route('initiatives.report', $this->initiative))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(['خبز الشتاء', $this->initiative->sponsor->name, '100 كغ', '1,500.00 شيكل', 'لجنة المخيم', 'مخيم النور', 'بيع 4 كغ بمبلغ 10.00 شيكل'])
            ->assertDontSee('أبو سامي');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->actingAs($cashier)->get(route('initiatives.report', $this->initiative))->assertForbidden();
    }

    public function test_the_initiatives_screen_links_to_the_chosen_period(): void
    {
        Livewire::actingAs($this->owner)->test(Show::class, ['initiative' => $this->initiative])
            ->assertSeeHtml('/report"')
            ->set('reportFrom', '2026-12-01')
            ->assertSeeHtml('/report?from=2026-12-01"');
    }
}
