<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\Reports\Shifts as ShiftsReport;
use App\Livewire\Shifts\Close;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\AlertService;
use App\Services\CancellationService;
use App\Services\ExpenseService;
use App\Services\SaleService;
use App\Services\ShiftReportService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The internet was down when the shift ended, or it was forgotten: it is
 * closed later at the time it ended, so the next one can begin where it did.
 */
class ShiftEndedEarlierTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Shift $shift;

    private ShiftService $shifts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shifts = app(ShiftService::class);
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct(Product::query()->sole())->startingAt($this->at('2026-11-01 04:00'))->create(['created_by' => $this->owner->id]);

        // Monday 16 November: opened at 6:00, and the internet came back at 18:00.
        $this->travelTo('2026-11-16 06:00');
        $this->shift = $this->shifts->open($this->cashier, '200');
        $this->travelTo('2026-11-16 18:00');
        $this->actingAs($this->cashier);
    }

    private function at(string $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment);
    }

    private function page(User $cashier, string $at, string $page, string $kilos = '2'): Invoice
    {
        return app(SaleService::class)->sellDirect($cashier, (string) Str::uuid(), $kilos, PaymentMethod::Cash, soldAt: $this->at($at), paperReference: $page);
    }

    private function closeAt(string $moment, string $counted = '200', ?string $note = 'انقطع الإنترنت', ?User $by = null): Shift
    {
        return $this->shifts->close($this->shift, $by ?? $this->cashier, $counted, $counted, $note, $this->at($moment));
    }

    private function refusal(string $field, callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            return $exception->errors()[$field][0];
        }

        $this->fail('It was accepted.');
    }

    public function test_two_cashiers_who_changed_over_during_an_outage_both_balance(): void
    {
        $rana = User::factory()->create(['name' => 'رنا'])->assignRole(DefaultRole::Cashier);
        $this->page($this->cashier, '2026-11-16 13:30', '1');

        Livewire::test(Close::class, ['shift' => $this->shift])
            ->assertDontSee('ساعة الانتهاء')
            ->set('endedEarlier', true)
            ->assertSee('ساعة الانتهاء')
            ->assertDontSee('يوم الانتهاء')
            ->assertSee('النقد الذي عُدّ عند انتهائها')
            ->assertSee('فأدخلها أولاً')
            ->set('time', '١٤:٠٠')
            ->set('countedCash', '212')
            ->set('cashLeft', '150')
            ->set('note', 'انقطع الإنترنت')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee('الاثنين 16 نوفمبر، 14:00')
            ->call('close')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'أُغلقت الوردية، والنقد مطابق.', type: 'success')
            ->assertSee('كُتب وقت الإغلاق باليد، وسُجّل 16 نوفمبر، 18:00')
            ->assertSee('السبب: انقطع الإنترنت');

        $this->shift->refresh();
        $this->assertSame('2026-11-16 14:00:00', $this->shift->closed_at?->toDateTimeString());
        $this->assertTrue($this->shift->wasClosedLate());

        // The evening began where the morning ended, which an ordinary close at 18:00 refused.
        Livewire::actingAs($rana)->test(Current::class)
            ->set('startedEarlier', true)
            ->set('startTime', '14:00')
            ->set('startReason', 'انقطع الإنترنت')
            ->set('openingCash', '150')
            ->call('open')
            ->assertHasNoErrors();
        $evening = $this->shifts->openShiftOf($rana);
        $this->assertNotNull($evening);
        $this->page($rana, '2026-11-16 14:10', '1', '3');
        $this->travelTo('2026-11-16 21:00');
        $this->assertSame('0.00', $this->shifts->close($evening, $rana, '168', '168')->difference);

        // And the report finds nothing missing between the two.
        $report = app(ShiftReportService::class)->report($this->owner, ReportPeriod::between($this->at('2026-11-16'), $this->at('2026-11-16')));
        $this->assertSame(0, $report['totals']['handover_off']);
    }

    public function test_an_end_written_by_hand_is_logged_with_its_time_and_reason_and_an_ordinary_one_is_not(): void
    {
        $this->closeAt('2026-11-16 14:00');
        $changes = collect((new ActivityEntry(Activity::query()->where('description', ActivityDescription::ShiftClosed->value)->sole()))->changes());

        $this->assertSame('16 نوفمبر 2026، 14:00', $changes->firstWhere('label', 'وقت الإغلاق')['new']);
        $this->assertSame('انقطع الإنترنت', $changes->firstWhere('label', 'السبب')['new']);

        $ordinary = $this->shifts->close($this->shifts->open($this->cashier, '200'), $this->cashier, '200', '200');
        $entry = Activity::query()->where('description', ActivityDescription::ShiftClosed->value)->latest('id')->firstOrFail();

        $this->assertFalse($ordinary->fresh()?->wasClosedLate());
        $this->assertNotContains('وقت الإغلاق', collect((new ActivityEntry($entry))->changes())->pluck('label')->all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function impossibleEnds(): array
    {
        return ['still to come' => ['2026-11-16 18:01'], 'before it opened' => ['2026-11-16 05:59'], 'the day before' => ['2026-11-15 20:00']];
    }

    #[DataProvider('impossibleEnds')]
    public function test_the_end_is_between_the_opening_and_now(string $endedAt): void
    {
        $this->assertSame('اكتب وقتاً بين فتح الوردية (16 نوفمبر، 06:00) والآن.', $this->refusal('ended_at', fn () => $this->closeAt($endedAt)));
        $this->assertTrue($this->shift->fresh()?->isOpen());
    }

    public function test_the_end_is_not_before_the_last_sale_but_a_cancelled_paper_page_does_not_hold_it_back(): void
    {
        $this->page($this->cashier, '2026-11-16 13:30', '1');
        // Written as 15:30 by mistake.
        $wrong = $this->page($this->cashier, '2026-11-16 15:30', '2');

        $this->assertSame("الفاتورة {$wrong->number} في هذه الوردية صدرت 16 نوفمبر، 15:30. اكتب وقتاً بعدها.", $this->refusal('ended_at', fn () => $this->closeAt('2026-11-16 14:00', '224')));

        app(CancellationService::class)->cancel($wrong, $this->owner, 'كُتبت الساعة خطأ', PaymentMethod::Cash, $this->shift);
        $this->refusal('ended_at', fn () => $this->closeAt('2026-11-16 13:29', '212'));

        // At the very minute of the last sale, and the cancelled page left the drawer as it was.
        $this->assertSame('0.00', $this->closeAt('2026-11-16 13:30', '212')->difference);
    }

    public function test_an_ordinary_sale_later_cancelled_still_shows_the_shift_was_working(): void
    {
        $sale = app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash);
        app(CancellationService::class)->cancel($sale, $this->owner, 'أعاد الزبون الخبز', PaymentMethod::Cash, $this->shift);

        $this->travelTo('2026-11-16 19:00');
        $this->assertStringContainsString("الفاتورة {$sale->number} ", $this->refusal('ended_at', fn () => $this->closeAt('2026-11-16 17:00')));
    }

    public function test_an_expense_of_the_outage_recorded_afterwards_counts_and_does_not_hold_the_end_back(): void
    {
        // Paid from the drawer at noon, entered once the internet was back.
        app(ExpenseService::class)->record($this->owner, [
            'category_id' => (string) ExpenseCategory::query()->where('name', 'غاز ووقود')->sole()->id,
            'amount' => '50',
            'spent_on' => '2026-11-16',
            'method' => 'drawer_cash',
            'shift_id' => (string) $this->shift->id,
            'reference' => '',
            'note' => 'جرة غاز للفرن',
        ], (string) Str::uuid());

        $this->assertSame('0.00', $this->closeAt('2026-11-16 14:00', '150')->difference);
    }

    public function test_the_time_and_the_reason_are_required_under_their_own_fields(): void
    {
        $screen = Livewire::test(Close::class, ['shift' => $this->shift])
            ->set('endedEarlier', true)
            ->set('countedCash', '200')
            ->set('cashLeft', '200');

        $screen->call('review')->assertHasErrors('time')->assertSet('reviewing', false);
        $screen->set('time', '14:00')->call('review')->assertHasErrors('note')->assertHasNoErrors('time');
        // Refused before the confirmation, not after it.
        $screen->set('note', 'انقطع الإنترنت')->set('time', '05:00')->call('review')->assertHasErrors('time')->assertSet('reviewing', false);

        $this->refusal('note', fn () => $this->closeAt('2026-11-16 14:00', note: null));
        $this->refusal('note', fn () => $this->closeAt('2026-11-16 14:00', note: 'نت'));
        $this->assertTrue($this->shift->fresh()?->isOpen());
    }

    public function test_the_time_is_ignored_once_the_choice_is_switched_off(): void
    {
        Livewire::test(Close::class, ['shift' => $this->shift])
            ->set('endedEarlier', true)
            ->set('time', '14:00')
            ->set('endedEarlier', false)
            ->assertSet('time', '')
            ->set('countedCash', '200')
            ->set('cashLeft', '200')
            ->call('review')
            ->call('close')
            ->assertHasNoErrors();

        $this->assertSame('2026-11-16 18:00:00', $this->shift->fresh()?->closed_at?->toDateTimeString());
    }

    public function test_a_forgotten_shift_is_closed_by_the_owner_on_the_day_it_ended_and_the_next_one_can_start_early(): void
    {
        $this->travelTo('2026-11-17 09:00');

        Livewire::actingAs($this->owner)->test(Close::class, ['shift' => $this->shift])
            ->set('endedEarlier', true)
            ->assertSee('أمس، الاثنين 16 نوفمبر')
            ->set('time', '00:30')
            ->set('countedCash', '200')
            ->set('cashLeft', '200')
            ->set('note', 'نسي الإغلاق قبل الخروج')
            // Which day is never guessed.
            ->call('review')
            ->assertHasErrors('day')
            ->set('day', '2026-11-16')
            ->assertSee('تُغلق بتاريخ الثلاثاء 17 نوفمبر، 00:30.')
            ->call('review')
            ->call('close')
            ->assertHasNoErrors()
            ->assertSee('بيد أبو خالد');

        $this->assertSame('2026-11-17 00:30:00', $this->shift->fresh()?->closed_at?->toDateTimeString());
        $this->assertTrue($this->shifts->open($this->cashier, '200', $this->at('2026-11-17 05:00'), 'انقطع الإنترنت')->wasOpenedLate());
    }

    public function test_a_shortage_alerts_when_it_is_recorded_however_old_the_end_written_for_it(): void
    {
        // Forgotten for four days, then closed as ended the first evening.
        $this->travelTo('2026-11-20 10:00');
        $this->closeAt('2026-11-16 20:00', '150', 'نسيتُ إغلاقها');

        $alert = collect(app(AlertService::class)->for($this->owner))->firstWhere('key', 'shift_shortage');
        $this->assertNotNull($alert);
        $this->assertStringContainsString('في وردية سامي', $alert['detail']);
        // Its link opens a period the shift is listed in.
        $this->assertStringContainsString('from=2026-11-16', $alert['url']);

        $this->travelTo('2026-11-22 10:00');
        $this->assertNull(collect(app(AlertService::class)->for($this->owner))->firstWhere('key', 'shift_shortage'));
    }

    public function test_the_shifts_report_marks_an_end_written_by_hand_on_screen_and_on_paper(): void
    {
        $mark = 'كُتب وقت الإغلاق باليد، وسُجّل 16 نوفمبر، 18:00: انقطع الإنترنت';
        $print = route('reports.shifts.print', ['from' => '2026-11-16', 'to' => '2026-11-16']);
        $this->closeAt('2026-11-16 14:00');

        Livewire::actingAs($this->owner)->test(ShiftsReport::class)->assertSee($mark);
        $this->actingAs($this->owner)->get($print)->assertSee($mark);

        // An ordinary close carries no mark.
        $this->travelTo('2026-11-17 06:00');
        $shift = $this->shifts->open($this->cashier, '200');
        $this->travelTo('2026-11-17 14:00');
        $this->shifts->close($shift, $this->cashier, '200', '200');
        $this->get(route('reports.shifts.print', ['from' => '2026-11-17', 'to' => '2026-11-17']))->assertSee('سامي')->assertDontSee('باليد');
    }
}
