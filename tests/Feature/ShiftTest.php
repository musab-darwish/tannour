<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\DrawerDirection;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ShiftTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private ShiftService $shifts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->actingAs($this->cashier);
        $this->shifts = app(ShiftService::class);
    }

    // ---- Access ----------------------------------------------------------------

    public function test_cashiers_open_shifts_and_those_without_the_permission_cannot(): void
    {
        $this->get(route('shift'))->assertOk()->assertSee('لا توجد وردية مفتوحة');
        $this->get(route('home'))->assertSee(route('shift'));

        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        $this->actingAs($monitor)->get(route('shift'))->assertForbidden();
        $this->actingAs($monitor)->get(route('home'))->assertDontSee(route('shift'));
        Livewire::actingAs($monitor)->test(Current::class)->assertForbidden();
    }

    // ---- Opening -----------------------------------------------------------------

    public function test_a_shift_opens_with_the_cash_in_the_drawer(): void
    {
        $this->travelTo(today()->setTime(6, 30));

        Livewire::test(Current::class)
            ->set('openingCash', '250.5')
            ->call('open')
            ->assertHasNoErrors()
            ->assertSet('openingCash', '')
            ->assertDispatched('toast', message: 'فُتحت الوردية، وفي الدرج 250.50 ₪.', type: 'success')
            ->assertSee('النقد عند البدء')
            ->assertDontSee('لا توجد وردية مفتوحة');

        $shift = Shift::query()->firstOrFail();

        $this->assertTrue($shift->user->is($this->cashier));
        $this->assertSame('250.50', $shift->opening_cash);
        $this->assertSame(today()->setTime(6, 30)->toDateTimeString(), $shift->opened_at->toDateTimeString());
        $this->assertTrue($shift->isOpen());
    }

    public function test_an_empty_drawer_and_arabic_digits_are_accepted(): void
    {
        Livewire::test(Current::class)->set('openingCash', '٠')->call('open')->assertHasNoErrors();

        $this->assertSame('0.00', Shift::query()->firstOrFail()->opening_cash);
    }

    public function test_the_amount_is_validated_in_arabic_on_the_screen_and_in_the_service(): void
    {
        foreach (['', '-5', 'abc', '100000', '1.555', '1e3'] as $amount) {
            Livewire::test(Current::class)
                ->set('openingCash', $amount)
                ->call('open')
                ->assertHasErrors('openingCash');
        }

        Livewire::test(Current::class)->call('open')->assertSee('حقل المبلغ الافتتاحي مطلوب.');

        foreach (['-5', '100000', '1.555', ''] as $amount) {
            try {
                $this->shifts->open($this->cashier, $amount);
                $this->fail("Accepted [{$amount}]");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Shift::count());
    }

    // ---- One open shift per user ---------------------------------------------------

    public function test_a_user_cannot_open_a_second_shift(): void
    {
        $this->shifts->open($this->cashier, '100');

        try {
            $this->shifts->open($this->cashier, '100');
            $this->fail('A second shift was opened.');
        } catch (ValidationException $exception) {
            $this->assertStringStartsWith('لديك وردية مفتوحة منذ', $exception->validator->errors()->first());
        }

        $this->assertSame(1, Shift::count());
    }

    public function test_a_screen_left_open_in_another_tab_cannot_open_a_second_shift(): void
    {
        // The form was loaded before the shift was opened elsewhere.
        $staleTab = Livewire::test(Current::class)->set('openingCash', '100');

        $this->shifts->open($this->cashier, '100');

        $staleTab->call('open')->assertHasErrors('openingCash');

        $this->assertSame(1, Shift::count());
    }

    public function test_the_database_refuses_a_second_open_shift_that_bypasses_the_service(): void
    {
        Shift::factory()->for($this->cashier)->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Shift::factory()->for($this->cashier)->create();
    }

    public function test_closed_shifts_do_not_block_a_new_one_and_cashiers_do_not_block_each_other(): void
    {
        Shift::factory()->for($this->cashier)->closed()->count(2)->create();
        Shift::factory()->create();

        $this->shifts->open($this->cashier, '100');

        $this->assertSame(1, Shift::query()->open()->where('user_id', $this->cashier->id)->count());
        $this->assertSame(2, Shift::query()->open()->count());
    }

    // ---- Handing over the drawer ----------------------------------------------------------

    public function test_opening_shows_what_the_last_shift_counted_and_the_difference(): void
    {
        $previous = User::factory()->create(['name' => 'رامي']);
        Shift::factory()->for($previous)->closed()->create(['opening_cash' => '100.00', 'counted_cash' => '300.00']);

        $page = Livewire::test(Current::class)
            ->assertSee('رامي')
            ->assertSee('300.00')
            ->assertDontSee('مطابق');

        $page->set('openingCash', '250')->assertSee('أقل مما تُرك في الدرج عند إغلاق آخر وردية بـ')->assertSee('50.00');
        $page->set('openingCash', '٣٠٠')->assertSee('مطابق لما تُرك في الدرج عند إغلاق آخر وردية.');
        $page->set('openingCash', '320.5')->assertSee('أكثر مما تُرك في الدرج عند إغلاق آخر وردية بـ')->assertSee('20.50');
        $page->set('openingCash', 'abc')->assertDontSee('مما تُرك');
    }

    public function test_the_latest_closed_shift_is_the_one_compared(): void
    {
        Shift::factory()->closed()->create(['counted_cash' => '111.00', 'closed_at' => now()->subDays(2)]);
        Shift::factory()->closed()->create(['counted_cash' => '222.00', 'closed_at' => now()->subHour()]);

        $this->assertSame('222.00', $this->shifts->lastClosed()->counted_cash);
    }

    public function test_the_first_shift_ever_has_nothing_to_compare(): void
    {
        Livewire::test(Current::class)
            ->set('openingCash', '100')
            ->assertDontSee('آخر وردية');
    }

    // ---- A shift left open -------------------------------------------------------------

    public function test_a_shift_left_open_from_an_earlier_day_is_flagged(): void
    {
        $this->travelTo(today()->setTime(10, 0));
        $shift = Shift::factory()->for($this->cashier)->openedAt(today()->subDay()->setTime(18, 0))->create();

        $this->assertTrue($shift->isLeftOver());

        Livewire::test(Current::class)
            ->assertSee('ولم تُغلق')
            ->assertSee('ربما انقطعت الكهرباء');

        $shift->opened_at = today()->setTime(6, 0);
        $this->assertFalse($shift->isLeftOver());
    }

    public function test_a_night_shift_runs_to_the_end_of_the_working_day_not_to_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-11-17 22:00', 'Asia/Gaza'));
        $shift = $this->shifts->open($this->cashier, '100.00');

        foreach (['2026-11-18 00:30', '2026-11-18 03:59'] as $moment) {
            $this->travelTo(Carbon::parse($moment, 'Asia/Gaza'));

            $this->assertFalse($shift->fresh()->isLeftOver(), "Left over at {$moment}.");
            $this->assertTrue(Shift::query()->usable()->whereKey($shift->id)->exists());
        }

        $this->shifts->moveCash($shift, $this->cashier, DrawerDirection::In, '20.00', 'فكّة من صاحب المخبز');   // after midnight, same night

        // At 4 am a new working day starts: the shift is left over until its cash is counted.
        $this->travelTo(Carbon::parse('2026-11-18 04:00', 'Asia/Gaza'));
        $this->assertTrue($shift->fresh()->isLeftOver());
        $this->assertFalse(Shift::query()->usable()->whereKey($shift->id)->exists());

        $this->expectException(ValidationException::class);
        $this->shifts->moveCash($shift->fresh(), $this->cashier, DrawerDirection::In, '20.00', 'فكّة من صاحب المخبز');
    }

    public function test_a_shift_is_never_deleted(): void
    {
        $shift = Shift::factory()->create();

        $this->expectException(LogicException::class);
        $shift->delete();
    }

    // ---- Activity log -------------------------------------------------------------------

    public function test_opening_is_logged_with_the_amount(): void
    {
        $shift = $this->shifts->open($this->cashier, '200');

        $activity = Activity::where('description', ActivityDescription::ShiftOpened->value)->firstOrFail();
        $entry = new ActivityEntry($activity);

        $this->assertSame('shifts', $activity->log_name);
        $this->assertTrue($activity->causer->is($this->cashier));
        $this->assertSame("وردية #{$shift->id}", $entry->subjectName());
        $this->assertSame('200.00 ₪', collect($entry->changes())->firstWhere('label', 'المبلغ الافتتاحي')['new']);
    }
}
