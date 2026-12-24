<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Livewire\Reports\Shifts;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\ShiftReportService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The shifts report: each shift as saved at its count, by the working
 * day it was opened; shortages and excesses never netted; the handover
 * between two shifts worked out from what the first left behind.
 */
class ShiftReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $sami;

    private User $rana;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->sami = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->rana = User::factory()->create(['name' => 'رنا'])->assignRole(DefaultRole::Cashier);
    }

    /** A closed shift: opened with $opening, counted $counted against $expected, leaving $left. */
    private function shift(User $cashier, string $opened, string $closed, string $opening, string $expected, string $counted, string $left, ?User $closer = null, ?string $note = null): Shift
    {
        return Shift::factory()->create([
            'user_id' => $cashier->id,
            'opened_at' => $opened,
            'opening_cash' => $opening,
            'closed_at' => $closed,
            'expected_cash' => $expected,
            'counted_cash' => $counted,
            'difference' => bcsub($counted, $expected, 2),
            'cash_left' => $left,
            'closed_by' => ($closer ?? $cashier)->id,
            'close_note' => $note,
        ]);
    }

    private function report(string $from, string $to): array
    {
        return app(ShiftReportService::class)->report($this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_each_cashier_has_shortages_and_excesses_apart(): void
    {
        $first = $this->shift($this->sami, '2026-11-16 06:00', '2026-11-16 14:00', '200', '900', '890', '200');
        $this->shift($this->rana, '2026-11-16 14:05', '2026-11-16 22:00', '200', '700', '700', '150');
        $this->shift($this->sami, '2026-11-17 06:00', '2026-11-17 14:00', '150', '800', '810', '200');
        $this->shift($this->sami, '2026-11-18 06:00', '2026-11-18 09:00', '200', '500', '497.50', '200');

        Payment::factory()->create(['shift_id' => $first->id, 'amount' => '700.00']);
        Payment::factory()->transfer(TransferMethod::factory()->create())->create(['shift_id' => $first->id, 'amount' => '60.00']);
        Invoice::factory()->create(['shift_id' => $first->id, 'subtotal' => '12.00', 'discount' => '2.00', 'total' => '10.00', 'paid' => '10.00']);
        Invoice::factory()->create(['shift_id' => $first->id]);

        $report = $this->report('2026-11-16', '2026-11-18');

        $this->assertSame(['closed' => 4, 'open' => 0, 'short' => '12.50', 'over' => '10.00', 'handed_over' => '2147.50', 'handover_off' => 0], $report['totals']);

        [$sami, $rana] = $report['cashiers'];
        $this->assertSame('سامي', $sami['user']->name, 'the one most short comes first');
        $this->assertSame(
            ['shifts' => 3, 'sales' => 2, 'cash_in' => '700.00', 'transfers' => '60.00', 'short' => '12.50', 'over' => '10.00', 'worst' => '10.00', 'off' => 3, 'discounts' => 1, 'discounts_total' => '2.00'],
            collect($sami)->except('user')->all(),
        );
        $this->assertSame(['short' => '0.00', 'over' => '0.00', 'worst' => null, 'off' => 0], collect($rana)->only(['short', 'over', 'worst', 'off'])->all());
    }

    public function test_the_handover_shows_cash_missing_between_two_shifts(): void
    {
        // Before the period: Rana left 150 in the drawer.
        $this->shift($this->rana, '2026-11-15 14:00', '2026-11-15 22:00', '200', '600', '600', '150');
        // Sami opened with 140 the next morning: 10 went missing overnight.
        $sami = $this->shift($this->sami, '2026-11-16 06:00', '2026-11-16 14:00', '140', '640', '640', '200');
        $rana = $this->shift($this->rana, '2026-11-16 14:05', '2026-11-16 22:00', '200', '500', '500', '200');

        $report = $this->report('2026-11-16', '2026-11-16');
        $handovers = collect($report['shifts'])->mapWithKeys(fn (array $line): array => [$line['shift']->id => $line['handover']]);

        $this->assertSame([$sami->id => '-10.00', $rana->id => '0.00'], $handovers->all());
        $this->assertSame(1, $report['totals']['handover_off']);
    }

    public function test_a_shift_closed_by_another_and_a_forgotten_open_one_are_marked(): void
    {
        $this->shift($this->sami, '2026-11-16 22:00', '2026-11-17 08:00', '200', '300', '300', '200', $this->owner, 'نسي الكاشير إغلاقها');
        Shift::factory()->create(['user_id' => $this->rana->id, 'opened_at' => '2026-11-17 14:00', 'opening_cash' => '200']);
        // 3 am on the 19th is still the 18th's working day.
        Shift::factory()->create(['user_id' => $this->sami->id, 'opened_at' => '2026-11-19 03:00', 'opening_cash' => '200']);

        $lines = collect($this->report('2026-11-16', '2026-11-18')['shifts']);

        $this->assertSame([true, false, false], $lines->pluck('closed_by_other')->all());
        $this->assertSame([false, true, false], $lines->pluck('forgotten')->all());
        $this->assertSame(['closed' => 1, 'open' => 2], collect($this->report('2026-11-16', '2026-11-18')['totals'])->only(['closed', 'open'])->all());
    }

    public function test_the_screen_and_its_print_page_show_the_report(): void
    {
        $this->shift($this->sami, '2026-11-18 06:00', '2026-11-18 09:00', '200', '500', '490', '200', $this->owner, 'انقطعت الكهرباء');

        Livewire::actingAs($this->owner)->test(Shifts::class)
            ->assertSee('حسب الكاشير')
            ->assertSee('سامي')
            ->assertSee('أغلقها أبو خالد: انقطعت الكهرباء')
            ->assertSee('عجز')
            // Counted in Arabic: not "فرق في 1" nor "0 فاتورة".
            ->assertSee('فرق في وردية واحدة')
            ->assertSee('لا فواتير');

        $this->actingAs($this->owner)
            ->get(route('reports.shifts.print', ['from' => '2026-11-18', 'to' => '2026-11-18']))
            ->assertOk()
            ->assertSee('تقرير الورديات')
            ->assertSee('عجز 10.00 شيكل');
    }

    public function test_only_who_may_see_reports_gets_it(): void
    {
        $this->actingAs($this->sami)->get(route('reports.shifts'))->assertForbidden();
        $this->actingAs($this->sami)->get(route('reports.shifts.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(ShiftReportService::class)->report($this->sami, ReportPeriod::fromInput(null, null));
    }
}
