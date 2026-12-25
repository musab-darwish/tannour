<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Livewire\Reports\Sales;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\SalesReportService;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The sales report: sold by the day an invoice was issued, received by
 * the day the money came, both by working day (starting 4 am).
 */
class SalesReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
    }

    /** A sale of $kg at 6.00, issued at a moment, with an optional discount. */
    private function sale(string $at, string $kg = '2', array $attributes = []): Invoice
    {
        $subtotal = bcmul($kg, '6', 2);
        $discount = $attributes['discount'] ?? '0.00';
        $total = bcsub($subtotal, $discount, 2);

        $invoice = Invoice::factory()->create([
            'issued_at' => $at,
            'issued_by' => $this->cashier->id,
            'subtotal' => $subtotal,
            'total' => $total,
            'paid' => $total,
            ...$attributes,
        ]);

        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => $kg, 'unit_price' => '6.00', 'total' => $subtotal]);

        return $invoice;
    }

    private function report(string $from, string $to): array
    {
        return app(SalesReportService::class)->report($this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_sales_are_grouped_by_kind_of_sale_by_working_day(): void
    {
        $this->sale('2026-11-18 08:00', '2');
        // 3 am on the 19th still belongs to the 18th; 3 am on the 18th to the 17th.
        $this->sale('2026-11-19 03:00', '1.5');
        $this->sale('2026-11-18 03:00', '5');

        $this->sale('2026-11-18 09:00', '3', ['initiative_id' => Initiative::factory()->subsidized()->create()->id]);
        $this->sale('2026-11-18 11:00', '10', ['type' => 'institution', 'status' => InvoiceStatus::Unpaid, 'paid' => '0.00', 'customer_id' => Customer::factory()->institution()->create()->id]);
        $fee = Invoice::factory()->create(['type' => 'flour_service', 'issued_at' => '2026-11-18 07:00', 'subtotal' => '50.00', 'total' => '50.00', 'paid' => '50.00']);
        FlourDeposit::factory()->active()->create(['invoice_id' => $fee->id]);

        // Cancelled: never sold, even if cancelled another day.
        $this->sale('2026-11-18 12:00', '4', ['status' => InvoiceStatus::Cancelled, 'cancelled_at' => '2026-11-20 08:00', 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'وزن خاطئ']);

        $report = $this->report('2026-11-18', '2026-11-18');
        $kinds = collect($report['kinds'])->keyBy('key');

        $this->assertSame([2, '3.500', '21.00'], [$kinds['direct']['count'], $kinds['direct']['kg'], $kinds['direct']['total']]);
        $this->assertSame([1, '3.000', '18.00'], [$kinds['subsidized']['count'], $kinds['subsidized']['kg'], $kinds['subsidized']['total']]);
        $this->assertSame([1, '10.000', '60.00'], [$kinds['institution']['count'], $kinds['institution']['kg'], $kinds['institution']['total']]);
        $this->assertSame([1, '25.000', '50.00'], [$kinds['flour_service']['count'], $kinds['flour_service']['kg'], $kinds['flour_service']['total']]);
        $this->assertSame(['count' => 5, 'kg' => '41.500', 'total' => '149.00'], $report['sold']);
        $this->assertSame([], $report['daily'], 'one day needs no day-by-day table');

        // The cancellation shows on the day it happened, not on the day of the sale.
        $this->assertTrue($report['cancelled']->isEmpty());
        $this->assertSame(['وزن خاطئ'], $this->report('2026-11-20', '2026-11-20')['cancelled']->pluck('cancelled_reason')->all());
    }

    public function test_money_received_is_counted_by_way_of_payment_less_refunds(): void
    {
        $bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $wallet = TransferMethod::factory()->create(['name' => 'جوال باي']);

        Payment::factory()->create(['amount' => '30.00', 'received_at' => '2026-11-18 08:00']);
        Payment::factory()->create(['amount' => '20.00', 'received_at' => '2026-11-19 02:00']);
        Payment::factory()->transfer($bank)->create(['amount' => '100.00', 'received_at' => '2026-11-18 09:00']);
        Payment::factory()->transfer($wallet)->create(['amount' => '15.00', 'received_at' => '2026-11-18 09:30']);
        Payment::factory()->transfer($wallet)->create(['amount' => '40.00', 'received_at' => '2026-11-18 10:00', 'status' => PaymentStatus::Pending, 'confirmed_at' => null, 'confirmed_by' => null]);
        Payment::factory()->transfer($wallet)->create(['amount' => '9.00', 'received_at' => '2026-11-18 10:00', 'status' => PaymentStatus::Rejected, 'confirmed_at' => null, 'confirmed_by' => null, 'rejected_at' => '2026-11-18 10:05', 'rejected_by' => $this->owner->id, 'rejected_reason' => 'لم تصل']);
        Payment::factory()->create(['kind' => PaymentKind::Refund, 'amount' => '12.00', 'received_at' => '2026-11-18 11:00']);
        // Another day.
        Payment::factory()->create(['amount' => '500.00', 'received_at' => '2026-11-17 12:00']);

        $received = $this->report('2026-11-18', '2026-11-18')['received'];

        $this->assertSame('50.00', $received['cash']);
        $this->assertSame([['name' => 'بنك فلسطين', 'amount' => '100.00'], ['name' => 'جوال باي', 'amount' => '15.00']], $received['transfers']);
        $this->assertSame(['40.00', 1], [$received['pending'], $received['pending_count']]);
        $this->assertSame(['12.00', '0.00'], [$received['refunds_cash'], $received['refunds_transfer']]);
        $this->assertSame('153.00', $received['net']);
    }

    public function test_discounts_are_totalled_by_who_gave_them(): void
    {
        $this->sale('2026-11-18 08:00', '2', ['discount' => '2.00']);
        $this->sale('2026-11-18 09:00', '3', ['discount' => '1.00']);
        $this->sale('2026-11-18 09:30', '1', ['discount' => '1.50', 'issued_by' => $this->owner->id]);
        $this->sale('2026-11-18 10:00', '2');

        $discounts = $this->report('2026-11-18', '2026-11-18')['discounts'];

        $this->assertSame(['count' => 3, 'total' => '4.50'], ['count' => $discounts['count'], 'total' => $discounts['total']]);
        $this->assertSame([['name' => 'سامي', 'count' => 2, 'total' => '3.00'], ['name' => 'أبو خالد', 'count' => 1, 'total' => '1.50']], $discounts['by']);
    }

    public function test_a_longer_period_lists_every_day_even_one_without_sales(): void
    {
        $this->sale('2026-11-14 08:00', '2');
        $this->sale('2026-11-16 08:00', '1');
        $this->sale('2026-11-16 09:00', '1');

        // An institution's delivery: its own column beside the shop's.
        Invoice::factory()->forInstitution()->create(['issued_at' => '2026-11-16 07:00', 'subtotal' => '300.00', 'total' => '300.00']);

        $daily = $this->report('2026-11-14', '2026-11-18')['daily'];

        $this->assertCount(5, $daily);
        $this->assertSame(
            [['2026-11-14', 1, '12.00', '0.00', '12.00'], ['2026-11-15', 0, '0.00', '0.00', '0.00'], ['2026-11-16', 3, '12.00', '300.00', '312.00'], ['2026-11-17', 0, '0.00', '0.00', '0.00'], ['2026-11-18', 0, '0.00', '0.00', '0.00']],
            array_map(fn (array $day): array => [$day['day']->toDateString(), $day['count'], $day['shop'], $day['institutions'], $day['total']], $daily),
        );
        $this->assertSame(['2.000', '0.000', '2.000'], [$daily[0]['kg'], $daily[1]['kg'], $daily[2]['kg']]);
    }

    public function test_the_period_is_read_from_the_address_bar_as_untrusted(): void
    {
        $swapped = ReportPeriod::fromInput('2026-11-18', '2026-11-01');
        $this->assertSame(['2026-11-01', '2026-11-18'], [$swapped->from->toDateString(), $swapped->to->toDateString()]);

        $broken = ReportPeriod::fromInput('2026-02-30', 'غدا');
        $this->assertSame(['2026-11-18', '2026-11-18'], [$broken->from->toDateString(), $broken->to->toDateString()]);
        $this->assertSame('today', $broken->preset());

        // Before 4 am the working day is still yesterday.
        $this->travelTo('2026-11-19 03:00');
        $this->assertSame('2026-11-18', ReportPeriod::fromInput(null, null)->from->toDateString());

        $this->travelTo('2026-11-18 10:00');
        $presets = ReportPeriod::presets();
        $this->assertSame(['2026-11-14', '2026-11-18'], [$presets['week']['period']->from->toDateString(), $presets['week']['period']->to->toDateString()]);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$presets['last_month']['period']->from->toDateString(), $presets['last_month']['period']->to->toDateString()]);
        $this->assertSame('1 – 18 نوفمبر 2026', ReportPeriod::between(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-18'))->label());
    }

    public function test_the_screen_shows_the_report_and_switches_period(): void
    {
        $this->sale('2026-11-18 08:00', '2');
        $this->sale('2026-11-16 08:00', '5');

        Livewire::actingAs($this->owner)->test(Sales::class)
            ->assertSet('from', '2026-11-18')
            ->assertSee('بيع مباشر')
            ->assertSee('12.00')
            ->assertDontSee('يوماً بيوم')
            ->call('usePreset', 'week')
            ->assertSet('from', '2026-11-14')
            ->assertSet('to', '2026-11-18')
            ->assertSee('42.00')
            ->assertSee('يوماً بيوم')
            ->call('usePreset', 'nonsense')
            ->assertSet('from', '2026-11-14');

        $this->actingAs($this->owner)
            ->get(route('reports.sales.print', ['from' => '2026-11-14', 'to' => '2026-11-18']))
            ->assertOk()
            ->assertSee('تقرير المبيعات')
            ->assertSee('42.00 شيكل')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_only_who_may_see_reports_gets_them(): void
    {
        $this->actingAs($this->cashier)->get(route('reports.sales'))->assertForbidden();
        $this->actingAs($this->cashier)->get(route('reports.sales.print'))->assertForbidden();
        $this->actingAs($this->owner)->get(route('reports.sales'))->assertOk()->assertSee('التقارير');

        $this->expectException(AuthorizationException::class);
        app(SalesReportService::class)->report($this->cashier, ReportPeriod::fromInput(null, null));
    }
}
