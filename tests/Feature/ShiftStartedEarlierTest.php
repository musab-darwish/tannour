<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PriceType;
use App\Livewire\Reports\Shifts as ShiftsReport;
use App\Livewire\Sales\PaperBook;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The internet was down before the shift could be opened: the cashier sold
 * from the paper book, and opens the shift later at the time it began.
 */
class ShiftStartedEarlierTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private ShiftService $shifts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        // Monday 16 November, 9:00: the internet came back.
        $this->travelTo('2026-11-16 09:00');

        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shifts = app(ShiftService::class);
        $this->actingAs($this->cashier);
    }

    private function at(string $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment);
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

    public function test_the_shift_opens_at_the_time_work_began_and_takes_the_paper_book(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct(Product::query()->sole())->startingAt($this->at('2026-11-01 04:00'))->create(['created_by' => $this->owner->id]);

        Livewire::test(Current::class)
            ->assertDontSee('ساعة البدء')
            ->set('startedEarlier', true)
            ->assertSee('النقد في الدرج قبل أول بيع')
            ->set('startTime', '06:00')
            ->set('startReason', 'انقطع الإنترنت')
            ->set('openingCash', '200')
            ->call('open')
            ->assertHasNoErrors()
            ->assertSet('startedEarlier', false)
            ->assertDispatched('toast', message: 'فُتحت الوردية منذ الساعة 06:00. أدخل الآن مبيعات الدفتر.', type: 'success')
            ->assertSee('كُتب وقتها باليد')
            ->assertSee(route('sell.paper'));

        $shift = Shift::query()->sole();
        $this->assertSame('2026-11-16 06:00:00', $shift->opened_at->toDateTimeString());
        $this->assertSame('2026-11-16 09:00:00', $shift->created_at->toDateTimeString());

        // A page from before the shift was recorded, which was refused until now.
        Livewire::test(PaperBook::class)
            ->set('page', '1')
            ->set('time', '06:20')
            ->set('quantity', '2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(Invoice::query()->sole()->shift->is($shift));

        // 200 before the first sale + 12 from the book: the drawer balances.
        $this->assertSame('0.00', $this->shifts->close($shift, $this->cashier, '212.00', '200.00')->difference);
    }

    public function test_a_start_written_by_hand_is_logged_with_its_time_and_reason_and_an_ordinary_one_is_not(): void
    {
        $this->shifts->open($this->cashier, '200', $this->at('2026-11-16 06:00'), '  انقطع الإنترنت ');
        $changes = collect((new ActivityEntry(Activity::query()->where('description', ActivityDescription::ShiftOpened->value)->sole()))->changes());

        $this->assertStringContainsString('06:00', $changes->firstWhere('label', 'وقت البدء')['new']);
        $this->assertSame('انقطع الإنترنت', $changes->firstWhere('label', 'السبب')['new']);

        $ordinary = $this->shifts->open($this->owner, '200');
        $entry = Activity::query()->where('description', ActivityDescription::ShiftOpened->value)->latest('id')->firstOrFail();

        $this->assertFalse($ordinary->wasOpenedLate());
        $this->assertSame(['المبلغ الافتتاحي'], collect((new ActivityEntry($entry))->changes())->pluck('label')->all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function impossibleStarts(): array
    {
        return [
            'still to come' => ['2026-11-16 09:01'],
            'before the working day' => ['2026-11-16 03:59'],
            'yesterday' => ['2026-11-15 18:00'],
        ];
    }

    #[DataProvider('impossibleStarts')]
    public function test_the_start_is_within_this_working_day_and_not_in_the_future(string $startedAt): void
    {
        $message = $this->refusal('started_at', fn () => $this->shifts->open($this->cashier, '200', $this->at($startedAt), 'انقطع الإنترنت'));

        $this->assertSame('اكتب وقتاً بين 04:00 (بداية يوم العمل) و09:00.', $message);
        $this->assertSame(0, Shift::count());
    }

    public function test_the_start_may_be_the_first_minute_of_the_working_day_even_after_midnight(): void
    {
        $this->travelTo('2026-11-17 01:00');

        Livewire::test(Current::class)
            ->set('startedEarlier', true)
            ->set('startTime', '٢٣:٣٠')
            ->set('startReason', 'انقطع الإنترنت')
            ->set('openingCash', '0')
            ->call('open')
            ->assertHasNoErrors();
        $this->assertSame('2026-11-16 23:30:00', Shift::query()->sole()->opened_at->toDateTimeString());

        $this->assertSame('2026-11-16 04:00:00', $this->shifts->open($this->owner, '0', $this->at('2026-11-16 04:00'), 'انقطع الإنترنت')->opened_at->toDateTimeString());
    }

    public function test_the_start_is_not_before_the_last_shift_was_closed_whoever_closed_it(): void
    {
        $rana = User::factory()->create(['name' => 'رنا'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($rana)->openedAt($this->at('2026-11-16 04:10'))->closed()->create(['closed_at' => '2026-11-16 07:15:00']);

        $message = $this->refusal('started_at', fn () => $this->shifts->open($this->cashier, '200', $this->at('2026-11-16 07:14'), 'انقطع الإنترنت'));
        $this->assertSame('آخر وردية (رنا) أُغلقت الساعة 07:15. اكتب وقتاً بعد إغلاقها.', $message);

        $this->assertTrue($this->shifts->open($this->cashier, '200', $this->at('2026-11-16 07:15'), 'انقطع الإنترنت')->wasOpenedLate());
    }

    public function test_the_time_and_the_reason_are_required_under_their_own_fields(): void
    {
        $screen = Livewire::test(Current::class)->set('startedEarlier', true)->set('openingCash', '200');

        $screen->call('open')->assertHasErrors('startTime');
        $screen->set('startTime', '25:00')->call('open')->assertHasErrors('startTime');
        $screen->set('startTime', '06:00')->set('startReason', 'نت')->call('open')->assertHasErrors('startReason')->assertHasNoErrors('startTime');
        $screen->set('startTime', '03:00')->set('startReason', 'انقطع الإنترنت')->call('open')->assertHasErrors('startTime');

        $this->refusal('reason', fn () => $this->shifts->open($this->cashier, '200', $this->at('2026-11-16 06:00')));
        $this->refusal('reason', fn () => $this->shifts->open($this->cashier, '200', $this->at('2026-11-16 06:00'), str_repeat('ا', 201)));
        $this->assertSame(0, Shift::count());
    }

    public function test_the_time_is_ignored_once_the_choice_is_switched_off(): void
    {
        Livewire::test(Current::class)
            ->set('startedEarlier', true)
            ->set('startTime', '06:00')
            ->set('startedEarlier', false)
            ->set('openingCash', '200')
            ->call('open')
            ->assertHasNoErrors();

        $this->assertFalse(Shift::query()->sole()->wasOpenedLate());
    }

    // ---- Correcting a shift opened at the ordinary time by mistake --------------------

    public function test_a_shift_opened_late_by_mistake_is_put_right_with_its_cash_and_the_drawer_balances(): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, '6.00')->forProduct(Product::query()->sole())->startingAt($this->at('2026-11-01 04:00'))->create(['created_by' => $this->owner->id]);
        // 200 left in the drawer and 12 from the book, counted together at 9:00.
        $shift = $this->shifts->open($this->cashier, '212');
        $this->travelTo('2026-11-16 09:20');

        $page = fn () => Livewire::test(PaperBook::class)->set('page', '1')->set('time', '06:20')->set('quantity', '2')->call('save');
        $page()->assertHasErrors('time')->assertSee('فصحّح وقت البدء في شاشة الوردية');

        Livewire::test(Current::class)
            ->assertDontSee('حفظ التصحيح')
            ->assertSee('بعتَ من الدفتر قبل فتح الوردية؟')
            ->call('toggleCorrection')
            ->assertSee('كتبتَ عند الفتح 212.00 ₪')
            ->set('startTime', '06:00')
            ->set('openingCash', '٢٠٠')
            ->set('startReason', 'انقطع الإنترنت')
            ->call('correctStart')
            ->assertHasNoErrors()
            ->assertSet('correctingStart', false)
            ->assertDispatched('toast', message: 'صُحّح البدء: الساعة 06:00، وفي الدرج 200.00 ₪. أدخل الآن مبيعات الدفتر.', type: 'success')
            ->assertSee('كُتب وقتها باليد')
            ->assertDontSee('بعتَ من الدفتر قبل فتح الوردية؟');

        $shift->refresh();
        $this->assertSame(['2026-11-16 06:00:00', '2026-11-16 09:00:00', '200.00'], [$shift->opened_at->toDateTimeString(), $shift->created_at->toDateTimeString(), $shift->opening_cash]);

        $page()->assertHasNoErrors();
        $this->assertSame('0.00', $this->shifts->close($shift, $this->cashier, '212.00', '200.00')->difference);
    }

    public function test_a_correction_is_logged_with_what_was_there_before(): void
    {
        $shift = $this->shifts->open($this->cashier, '212');
        $this->shifts->correctStart($shift, $this->cashier, $this->at('2026-11-16 06:00'), '200', 'انقطع الإنترنت');

        $activity = Activity::query()->where('description', ActivityDescription::ShiftStartCorrected->value)->sole();
        $changes = collect((new ActivityEntry($activity))->changes())->keyBy('label');

        $this->assertTrue($activity->causer->is($this->cashier));
        $this->assertSame(['212.00 ₪', '200.00 ₪'], [$changes['المبلغ الافتتاحي']['old'], $changes['المبلغ الافتتاحي']['new']]);
        $this->assertStringContainsString('09:00', $changes['وقت البدء']['old']);
        $this->assertStringContainsString('06:00', $changes['وقت البدء']['new']);
        $this->assertSame('انقطع الإنترنت', $changes['السبب']['new']);
    }

    public function test_a_correction_keeps_the_limits_of_an_earlier_start(): void
    {
        $rana = User::factory()->create(['name' => 'رنا'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($rana)->openedAt($this->at('2026-11-16 04:10'))->closed()->create(['closed_at' => '2026-11-16 05:00:00']);
        $overlapping = Shift::factory()->for($rana)->openedAt($this->at('2026-11-16 08:00'))->create();
        $shift = $this->shifts->open($this->cashier, '200');
        // Closed after this one opened: it says nothing about when this one could begin.
        $this->travelTo('2026-11-16 10:00');
        $this->shifts->close($overlapping, $rana, '200', '200');

        $correct = fn (string $at, string $cash = '200', string $reason = 'انقطع الإنترنت') => $this->shifts->correctStart($shift, $this->cashier, $this->at($at), $cash, $reason);

        foreach (['2026-11-16 03:59', '2026-11-16 09:30'] as $outside) {
            $this->assertSame('اكتب وقتاً بين 04:00 (بداية يوم العمل) و09:00.', $this->refusal('started_at', fn () => $correct($outside)));
        }

        $this->assertStringContainsString('(رنا) أُغلقت الساعة 05:00', $this->refusal('started_at', fn () => $correct('2026-11-16 04:59')));
        $this->refusal('opening_cash', fn () => $correct('2026-11-16 06:00', '-5'));
        $this->refusal('reason', fn () => $correct('2026-11-16 06:00', '200', 'نت'));
        $this->assertSame('2026-11-16 09:00:00', $shift->fresh()->opened_at->toDateTimeString());

        $this->assertSame('2026-11-16 05:00:00', $correct('2026-11-16 05:00')->opened_at->toDateTimeString());
    }

    public function test_the_opening_cash_never_changes_without_the_mark_in_the_report(): void
    {
        $shift = $this->shifts->open($this->cashier, '212');

        $this->assertSame('اكتب وقتاً قبل فتح الوردية (09:00).', $this->refusal('started_at', fn () => $this->shifts->correctStart($shift, $this->cashier, $this->at('2026-11-16 09:00'), '150', 'انقطع الإنترنت')));
        $this->assertSame('212.00', $shift->fresh()->opening_cash);

        // Once marked, the amount alone may be put right; the same again is refused.
        $this->shifts->correctStart($shift, $this->cashier, $this->at('2026-11-16 06:00'), '212', 'انقطع الإنترنت');
        $again = fn () => $this->shifts->correctStart($shift, $this->cashier, $this->at('2026-11-16 06:00'), '200', 'كتبتُ المبلغ خطأ');
        $this->assertSame('200.00', $again()->opening_cash);
        $this->assertStringContainsString('ولا شيء يُصحَّح', $this->refusal('started_at', $again));
    }

    public function test_a_shift_left_open_since_yesterday_is_corrected_within_its_own_day(): void
    {
        $shift = $this->shifts->open($this->cashier, '200');
        $this->travelTo('2026-11-17 08:00');

        Livewire::test(Current::class)
            ->call('toggleCorrection')
            ->set('startTime', '06:00')
            ->set('openingCash', '200')
            ->set('startReason', 'انقطع الإنترنت')
            ->call('correctStart')
            ->assertHasNoErrors();

        $this->assertSame('2026-11-16 06:00:00', $shift->fresh()->opened_at->toDateTimeString());
    }

    public function test_only_its_own_cashier_corrects_a_shift_and_only_while_it_is_open(): void
    {
        $shift = $this->shifts->open($this->cashier, '200');
        $correct = fn (User $by) => $this->shifts->correctStart($shift, $by, $this->at('2026-11-16 06:00'), '200', 'انقطع الإنترنت');

        foreach ([$this->owner, User::factory()->create()->assignRole(DefaultRole::Monitor)] as $other) {
            try {
                $correct($other);
                $this->fail('Someone else corrected it.');
            } catch (AuthorizationException) {
                $this->assertFalse($shift->fresh()->wasOpenedLate());
            }
        }

        // From a screen left open while the shift was closed: nothing to correct.
        $screen = Livewire::test(Current::class)->call('toggleCorrection')->set('startTime', '06:00');
        $this->shifts->close($shift, $this->cashier, '200', '200');
        $screen->call('correctStart')->assertHasNoErrors()->assertSet('correctingStart', false);

        $this->assertStringContainsString('أُغلقت', $this->refusal('started_at', fn () => $correct($this->cashier)));
    }

    public function test_only_who_works_shifts_opens_one_at_an_earlier_time(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        $this->expectException(AuthorizationException::class);
        $this->shifts->open($monitor, '200', $this->at('2026-11-16 06:00'), 'انقطع الإنترنت');
    }

    public function test_the_shifts_report_marks_a_start_written_by_hand_open_and_closed_and_on_paper(): void
    {
        $mark = 'كُتب وقت الفتح باليد، وسُجّلت الساعة 09:00';
        $print = route('reports.shifts.print', ['from' => '2026-11-16', 'to' => '2026-11-16']);
        $shift = $this->shifts->open($this->cashier, '200', $this->at('2026-11-16 06:00'), 'انقطع الإنترنت');

        Livewire::actingAs($this->owner)->test(ShiftsReport::class)->assertSee($mark);
        $this->actingAs($this->owner)->get($print)->assertSee($mark);

        $this->travelTo('2026-11-16 14:00');
        $this->shifts->close($shift, $this->cashier, '200', '200');

        Livewire::actingAs($this->owner)->test(ShiftsReport::class)->assertSee($mark);
        $this->actingAs($this->owner)->get($print)->assertSee($mark);

        // An ordinary shift carries no mark.
        $this->travelTo('2026-11-17 06:00');
        $this->shifts->open($this->cashier, '200');
        $this->get(route('reports.shifts.print', ['from' => '2026-11-17', 'to' => '2026-11-17']))->assertSee('سامي')->assertDontSee('باليد');
    }
}
