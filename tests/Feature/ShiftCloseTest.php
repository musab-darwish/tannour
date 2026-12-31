<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Shifts\Close;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ShiftCloseTest extends TestCase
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
        $this->shift = $this->shifts->open($this->cashier, '100.00');

        $bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);

        $this->actingAs($this->cashier);
    }

    private function sell(string $kg, PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null): void
    {
        app(SaleService::class)->sellDirect(
            $this->cashier,
            (string) Str::uuid(),
            $kg,
            $method,
            $method === PaymentMethod::Transfer ? TransferMethod::factory()->create() : null,
            $reference,
        );
    }

    // ---- Expected cash ----------------------------------------------------------------

    public function test_expected_cash_comes_from_the_cash_movements_of_the_shift(): void
    {
        $this->sell('2');                                  // 13.00 cash
        $this->sell('1.5');                                // 9.80 cash
        $this->sell('1', PaymentMethod::Transfer, 'TX1001');  // 6.50 transfer: not in the drawer

        // Another cashier's cash goes into their own shift, not this one.
        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->shifts->open($other, '0');
        app(SaleService::class)->sellDirect($other, (string) Str::uuid(), '3', PaymentMethod::Cash);

        $summary = $this->shifts->summary($this->shift);

        $this->assertSame('22.80', $summary['cash_in']);
        $this->assertSame('122.80', $summary['expected']);
        $this->assertSame('6.50', $summary['transfers_total']);
        $this->assertSame(1, $summary['transfers_count']);
        $this->assertSame(3, $summary['sales_count']);
    }

    public function test_cash_refunds_lower_the_expected_cash(): void
    {
        $this->sell('2');
        Payment::factory()->create(['kind' => 'refund', 'amount' => '13.00', 'shift_id' => $this->shift->id, 'received_by' => $this->cashier->id]);

        $this->assertSame('100.00', $this->shifts->expectedCash($this->shift));
    }

    // ---- Closing ------------------------------------------------------------------------

    public function test_closing_records_the_count_and_the_shortage(): void
    {
        $this->sell('2');   // expected 113.00

        $shift = $this->shifts->close($this->shift, $this->cashier, '110.00', '50.00');

        $this->assertFalse($shift->isOpen());
        $this->assertSame('110.00', $shift->counted_cash);
        $this->assertSame('113.00', $shift->expected_cash);
        $this->assertSame('-3.00', $shift->difference);
        $this->assertSame('50.00', $shift->cash_left);
        $this->assertTrue($shift->closedBy->is($this->cashier));
        $this->assertFalse($shift->wasClosedByAnother());
    }

    public function test_after_closing_no_cash_is_taken_until_a_new_shift(): void
    {
        $this->shifts->close($this->shift, $this->cashier, '100.00', '100.00');

        try {
            $this->sell('1');
            $this->fail('Cash was taken into a closed shift.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('method', $exception->errors());
        }

        // The next shift opens and is compared with what was left.
        $this->assertSame('100.00', $this->shifts->lastClosed()->cash_left);
        $this->shifts->open($this->cashier, '100.00');
        $this->sell('1');
    }

    public function test_the_figures_are_validated(): void
    {
        foreach ([['abc', '0'], ['-1', '0'], ['10', '20'], ['10.555', '0'], ['1000000', '0']] as [$counted, $left]) {
            try {
                $this->shifts->close($this->shift, $this->cashier, $counted, $left);
                $this->fail("Closed with [{$counted}] / [{$left}].");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue($this->shift->fresh()->isOpen());
    }

    public function test_a_shift_closes_once(): void
    {
        $this->shifts->close($this->shift, $this->cashier, '100.00', '0');

        $this->expectException(ValidationException::class);
        $this->shifts->close($this->shift, $this->cashier, '100.00', '0');
    }

    public function test_a_closed_shift_never_changes_or_disappears(): void
    {
        $this->shifts->close($this->shift, $this->cashier, '100.00', '0');
        $shift = $this->shift->fresh();

        foreach ([fn () => $shift->update(['counted_cash' => '200.00']), fn () => $shift->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A closed shift was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([fn () => DB::table('shifts')->update(['counted_cash' => '200.00']), fn () => DB::table('shifts')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to a closed shift.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('100.00', $shift->fresh()->counted_cash);
    }

    public function test_the_database_keeps_the_closing_figures_consistent(): void
    {
        $this->expectException(QueryException::class);

        // A difference that is not counted − expected.
        Shift::factory()->closed()->create(['counted_cash' => '100.00', 'difference' => '5.00']);
    }

    // ---- A colleague's forgotten shift ------------------------------------------------------

    public function test_a_colleagues_shift_needs_the_permission_and_a_reason(): void
    {
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);

        try {
            $this->shifts->close($this->shift, $colleague, '100.00', '0', 'نسي الإغلاق');
            $this->fail('A cashier closed a colleague\'s shift.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->shifts->close($this->shift, $this->owner, '100.00', '0');
            $this->fail('Closed without a reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('note', $exception->errors());
        }

        // Whoever closes it is told the cashier's paper book goes in first.
        $this->actingAs($this->owner)->get(route('shifts.close', $this->shift))
            ->assertSeeText('هذه وردية سامي. إغلاقها يُسجَّل باسمك مع السبب. وإن كتب فيها مبيعات في دفتر الانقطاع فليُدخلها قبل الإغلاق');
        $this->actingAs($this->cashier)->get(route('shifts.close', $this->shift))->assertDontSeeText('دفتر الانقطاع');

        $shift = $this->shifts->close($this->shift, $this->owner, '100.00', '0', 'نسي الإغلاق قبل الخروج');

        $this->assertTrue($shift->wasClosedByAnother());
        $this->assertSame('نسي الإغلاق قبل الخروج', $shift->close_note);
    }

    public function test_the_permission_can_be_granted_to_one_person(): void
    {
        $supervisor = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $supervisor->givePermissionTo(Permission::CloseOthersShifts);

        $this->shifts->close($this->shift, $supervisor, '100.00', '0', 'انقطعت الكهرباء');

        $this->assertFalse($this->shift->fresh()->isOpen());
    }

    public function test_whoever_may_close_others_sees_their_open_shifts(): void
    {
        Livewire::actingAs($this->owner)->test(Current::class)
            ->assertSee('ورديات مفتوحة لموظفين آخرين')
            ->assertSee('سامي')
            ->assertSee(route('shifts.close', $this->shift));

        Livewire::actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))->test(Current::class)
            ->assertDontSee('ورديات مفتوحة لموظفين آخرين');
    }

    // ---- The screen -----------------------------------------------------------------------------

    public function test_the_close_screen_counts_blind_then_reviews_then_shows_the_result(): void
    {
        $this->sell('2');   // expected 113.00

        $this->get(route('shift'))->assertSee(route('shifts.close', $this->shift));

        Livewire::test(Close::class, ['shift' => $this->shift])
            ->assertDontSee('113.00')                     // blind: the expected amount is not shown
            ->set('countedCash', '١١٠')
            ->set('cashLeft', '50')
            ->assertSee('يُسلَّم')
            ->assertSee('60.00')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSet('reviewing', true)
            ->assertSee('لا يمكن تعديل الوردية بعد إغلاقها')
            ->call('close')
            ->assertDispatched('toast', message: 'أُغلقت الوردية، وفيها عجز 3.00 ₪.', type: 'warning')
            ->assertSee('عجز')
            ->assertSee('113.00')
            ->assertSee('رجوع إلى الوردية');

        $this->assertFalse($this->shift->fresh()->isOpen());
    }

    public function test_the_screen_refuses_leaving_more_than_was_counted(): void
    {
        Livewire::test(Close::class, ['shift' => $this->shift])
            ->set('countedCash', '50')
            ->set('cashLeft', '60')
            ->call('review')
            ->assertHasErrors('cashLeft');
    }

    public function test_the_browser_cannot_skip_the_review_or_change_the_shift(): void
    {
        Livewire::test(Close::class, ['shift' => $this->shift])
            ->set('countedCash', '100')
            ->set('cashLeft', '0')
            ->call('close');

        $this->assertTrue($this->shift->fresh()->isOpen());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Close::class, ['shift' => $this->shift])->set('shiftId', 999);
    }

    public function test_a_cashier_cannot_open_a_colleagues_close_screen(): void
    {
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($colleague)->get(route('shifts.close', $this->shift))->assertForbidden();
        $this->actingAs($this->owner)->get(route('shifts.close', $this->shift))->assertOk()->assertSee('سبب إغلاق وردية موظف آخر');
    }

    // ---- Activity log --------------------------------------------------------------------------

    public function test_closing_is_logged_with_its_figures(): void
    {
        $this->shifts->close($this->shift, $this->owner, '95.00', '0', 'انقطعت الكهرباء');

        $activity = Activity::where('description', ActivityDescription::ShiftClosed->value)->sole();
        $rows = collect((new ActivityEntry($activity))->changes())->keyBy('label');

        $this->assertTrue($activity->causer->is($this->owner));
        $this->assertSame('95.00 ₪', $rows['النقد المعدود']['new']);
        $this->assertSame('100.00 ₪', $rows['النقد المتوقع']['new']);
        $this->assertSame('-5.00 ₪', $rows['الفرق']['new']);
        $this->assertSame('سامي', $rows['وردية الموظف']['new']);
        $this->assertSame('انقطعت الكهرباء', $rows['السبب']['new']);
    }
}
