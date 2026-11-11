<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\DrawerDirection;
use App\Enums\Permission;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\DrawerMovement;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class DrawerMovementTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Shift $shift;

    private ShiftService $shifts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shifts = app(ShiftService::class);
        $this->shift = $this->shifts->open($this->cashier, '300.00');
        $this->actingAs($this->cashier);
    }

    public function test_cash_handed_over_and_change_added_change_the_expected_cash(): void
    {
        $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, '200', 'تسليم لصاحب المخبز');
        $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::In, '50', 'فكّة');

        $summary = $this->shifts->summary($this->shift);

        $this->assertSame('200.00', $summary['drawer_out']);
        $this->assertSame('50.00', $summary['drawer_in']);
        $this->assertSame('150.00', $summary['expected']);   // 300 − 200 + 50

        // Closing with what is really in the drawer now balances.
        $closed = $this->shifts->close($this->shift, $this->cashier, '150.00', '150.00');
        $this->assertSame('0.00', $closed->difference);
    }

    public function test_no_more_is_taken_out_than_the_drawer_should_hold(): void
    {
        try {
            $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, '300.01', 'تسليم');
            $this->fail('More cash was taken out than the drawer holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('300.00', $exception->errors()['amount'][0]);
        }

        $this->assertSame(0, DrawerMovement::count());
    }

    public function test_the_amount_and_the_reason_are_required(): void
    {
        foreach ([['0', 'تسليم'], ['-5', 'تسليم'], ['abc', 'تسليم'], ['10', ''], ['10', 'ت']] as [$amount, $note]) {
            try {
                $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, $amount, $note);
                $this->fail("Accepted [{$amount}] / [{$note}].");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_an_open_shift_of_today_moves_cash(): void
    {
        $this->shifts->close($this->shift, $this->cashier, '300.00', '300.00');

        $this->expectException(ValidationException::class);
        $this->shifts->moveCash($this->shift->fresh(), $this->cashier, DrawerDirection::Out, '10', 'تسليم');
    }

    public function test_a_colleagues_drawer_needs_the_permission_to_manage_their_shift(): void
    {
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);

        try {
            $this->shifts->moveCash($this->shift, $colleague, DrawerDirection::Out, '10', 'تسليم');
            $this->fail('A cashier moved cash in a colleague\'s drawer.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $colleague->givePermissionTo(Permission::CloseOthersShifts);
        $this->shifts->moveCash($this->shift, $colleague->fresh(), DrawerDirection::Out, '10', 'تسليم لصاحب المخبز');

        $this->assertSame(1, DrawerMovement::count());
    }

    public function test_a_movement_never_changes_or_disappears(): void
    {
        $movement = $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, '10', 'تسليم');

        foreach ([fn () => $movement->update(['amount' => '1.00']), fn () => $movement->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A drawer movement changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([fn () => DB::table('drawer_movements')->update(['amount' => '1.00']), fn () => DB::table('drawer_movements')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to a drawer movement.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_movement_is_logged(): void
    {
        $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, '200', 'تسليم لصاحب المخبز');

        $rows = collect((new ActivityEntry(Activity::where('description', ActivityDescription::DrawerCashMoved->value)->sole()))->changes())->keyBy('label');

        $this->assertSame('سحب من الدرج', $rows['الحركة']['new']);
        $this->assertSame('200.00 ₪', $rows['المبلغ']['new']);
        $this->assertSame('تسليم لصاحب المخبز', $rows['السبب']['new']);
    }

    // ---- The screen ----------------------------------------------------------------------

    public function test_the_shift_screen_records_and_lists_movements(): void
    {
        Livewire::test(Current::class)
            ->assertSee('حركات الدرج')
            ->set('drawerDirection', 'out')
            ->set('drawerAmount', '٢٠٠')
            ->set('drawerNote', 'تسليم لصاحب المخبز')
            ->call('moveCash')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'سُحب من الدرج 200.00 ₪.', type: 'success')
            ->assertSet('drawerAmount', '')
            ->assertSee('−200.00 ₪')
            ->set('drawerAmount', '1000')
            ->set('drawerNote', 'تسليم')
            ->call('moveCash')
            ->assertHasErrors('drawerAmount');

        $this->assertSame(1, DrawerMovement::count());
    }

    public function test_the_closing_summary_shows_the_movements(): void
    {
        $this->shifts->moveCash($this->shift, $this->cashier, DrawerDirection::Out, '200', 'تسليم');
        $this->shifts->close($this->shift, $this->cashier, '100.00', '100.00');

        $this->get(route('shifts.close', $this->shift))->assertSeeInOrder(['سُحب من الدرج', '200.00', 'النقد المتوقع', '100.00']);
    }
}
