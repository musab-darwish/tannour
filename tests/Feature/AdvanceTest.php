<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\DefaultRole;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Shifts\Current;
use App\Livewire\Workers\Editor;
use App\Models\Activity;
use App\Models\Shift;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Services\AdvanceService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class AdvanceTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private AdvanceService $advances;

    private Shift $shift;

    private Worker $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-06 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->advances = app(AdvanceService::class);
        $this->shift = Shift::factory()->create();   // 200 in the drawer
        $this->worker = Worker::factory()->create(['name' => 'أبو محمد', 'started_on' => '2026-10-01']);
    }

    /**
     * @param  array<string, string>  $input
     */
    private function give(array $input = [], ?string $token = null, ?User $by = null, ?Worker $worker = null): WorkerAdvance
    {
        return $this->advances->give($by ?? $this->accountant, $worker ?? $this->worker, [
            'amount' => '300',
            'installments' => '3',
            'given_on' => '2026-12-01',
            'method' => 'other_cash',
            'shift_id' => '',
            'reference' => '',
            'note' => '',
            ...$input,
        ], $token ?? (string) Str::uuid());
    }

    private function fromDrawer(string $amount): WorkerAdvance
    {
        return $this->give(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => $amount]);
    }

    public function test_an_advance_is_owed_and_paid_back_in_even_installments(): void
    {
        $advance = $this->give(['amount' => '١٠٠', 'note' => '  لعلاج ابنه ']);

        $this->assertSame(['100.00', 3, '2026-12-01', SupplierPaymentMethod::OtherCash, null, 'لعلاج ابنه'], [
            $advance->amount, $advance->installments, $advance->given_on->toDateString(), $advance->method, $advance->shift_id, $advance->note,
        ]);
        // The last installment takes what rounding left over.
        $this->assertSame(['33.33', '33.33', '33.34'], $advance->installmentAmounts());
        $this->assertSame(['50.00'], $this->give(['amount' => '50', 'installments' => '1'])->installmentAmounts());

        $this->assertSame('150.00', $this->advances->outstandingOf($this->worker));
        // Cash from outside the drawer leaves the count alone.
        $this->assertSame('200.00', app(ShiftService::class)->expectedCash($this->shift));
    }

    public function test_cash_from_a_drawer_is_given_today_and_lowers_the_count(): void
    {
        $advance = $this->give(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '80', 'given_on' => '2026-11-20']);

        $this->assertSame(['2026-12-06', $this->shift->id], [$advance->given_on->toDateString(), $advance->shift_id]);

        $summary = app(ShiftService::class)->summary($this->shift);
        $this->assertSame(['80.00', '120.00'], [$summary['advances'], $summary['expected']]);

        try {
            $this->fromDrawer('120.01');
            $this->fail('Gave more than the drawer holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('120.00', $exception->errors()['shift'][0]);
        }
    }

    public function test_wrong_input_is_refused(): void
    {
        $cases = [
            [['amount' => '0'], 'amount'],
            [['amount' => '12.345'], 'amount'],
            [['installments' => '0'], 'installments'],
            [['installments' => '25'], 'installments'],
            [['installments' => '1.5'], 'installments'],
            [['amount' => '0.05', 'installments' => '10'], 'installments'],
            [['given_on' => '2026-12-07'], 'given_on'],
            [['given_on' => '2026-09-30'], 'given_on'],
            [['method' => 'card'], 'method'],
            [['method' => 'transfer'], 'reference'],
            [['method' => 'drawer_cash', 'shift_id' => ''], 'shift'],
        ];

        foreach ($cases as [$input, $field]) {
            try {
                $this->give($input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors(), json_encode($input));
            }
        }

        $stopped = Worker::factory()->create(['is_active' => false]);

        try {
            $this->give(worker: $stopped);
            $this->fail('A stopped worker took an advance.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('موقوف', $exception->errors()['amount'][0]);
        }

        $this->assertSame(0, WorkerAdvance::query()->count());
    }

    public function test_the_same_request_gives_once_and_nothing_changes_it(): void
    {
        $token = (string) Str::uuid();
        $first = $this->give(token: $token);

        $this->assertTrue($first->is($this->give(token: $token)));
        $this->assertSame(1, WorkerAdvance::query()->count());

        foreach ([fn () => $first->update(['amount' => '1']), fn () => $first->delete()] as $change) {
            try {
                $change();
                $this->fail('The model changed an advance.');
            } catch (LogicException) {
            }
        }

        foreach ([fn () => DB::table('worker_advances')->update(['installments' => 1]), fn () => DB::table('worker_advances')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to an advance.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('worker_advances: an advance cannot', $exception->getMessage());
            }
        }
    }

    public function test_a_wrong_advance_is_cancelled_once_and_puts_the_cash_back(): void
    {
        $advance = $this->fromDrawer('80');
        $shifts = app(ShiftService::class);

        try {
            $this->advances->cancel($this->accountant, $advance, 'خطأ');
            $this->fail('Cancelled without a real reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->advances->cancel($this->accountant, $advance, 'سُجّلت مرتين');

        $this->assertSame(['سُجّلت مرتين', $this->accountant->id], [$advance->fresh()?->cancelled_reason, $advance->fresh()?->cancelled_by]);
        $this->assertSame('200.00', $shifts->expectedCash($this->shift));
        $this->assertSame('0.00', $this->advances->outstandingOf($this->worker));

        try {
            $this->advances->cancel($this->accountant, $advance, 'مرة ثانية');
            $this->fail('Cancelled twice.');
        } catch (ValidationException) {
        }

        try {
            DB::table('worker_advances')->where('id', $advance->id)->update(['cancelled_reason' => 'سبب آخر']);
            $this->fail('The database changed a cancelled advance.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('only be cancelled once', $exception->getMessage());
        }
    }

    public function test_cash_from_a_closed_shift_is_not_cancelled(): void
    {
        $advance = $this->fromDrawer('80');
        app(ShiftService::class)->close($this->shift, $this->shift->user->assignRole(DefaultRole::Cashier), '120', '120');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('أُغلقت');
        $this->advances->cancel($this->accountant, $advance, 'سُجّلت مرتين');
    }

    public function test_only_who_manages_payroll_gives_and_cancels(): void
    {
        $advance = $this->give();
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        foreach ([
            fn () => $this->give(by: $cashier),
            fn () => $this->advances->cancel($cashier, $advance, 'سُجّلت مرتين'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A cashier changed advances.');
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame(1, WorkerAdvance::query()->count());
        $this->assertFalse($advance->fresh()?->isCancelled());
    }

    public function test_the_log_tells_who_took_what_and_from_where(): void
    {
        $this->shift->user->update(['name' => 'سامي']);
        $advance = $this->give(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '60', 'installments' => '2']);
        $this->advances->cancel($this->accountant, $advance, 'سُجّلت مرتين');

        $given = Activity::where('description', ActivityDescription::AdvanceGiven->value)->sole();
        $entry = new ActivityEntry($given);
        $rows = collect($entry->changes())->keyBy('label');

        $this->assertSame(ActivityLogName::Workers->value, $given->log_name);
        $this->assertSame('سلفة أبو محمد', $entry->subjectName());
        $this->assertSame(['60.00 ₪', '2', '6 ديسمبر 2026', 'نقداً من درج وردية سامي'], [
            $rows['المبلغ']['new'], $rows['عدد الأقساط']['new'], $rows['التاريخ']['new'], $rows['طريقة الدفع']['new'],
        ]);
        $this->assertSame(ActivityLogName::Workers->value, Activity::where('description', ActivityDescription::AdvanceCancelled->value)->sole()->log_name);
    }

    public function test_the_worker_screen_gives_shows_and_cancels(): void
    {
        $other = $this->give(worker: Worker::factory()->create());

        $screen = Livewire::actingAs($this->accountant)->test(Editor::class, ['worker' => $this->worker])
            ->assertSet('advanceMethod', 'other_cash')
            ->set('advanceAmount', '')
            ->call('giveAdvance')
            ->assertHasErrors('advanceAmount')
            ->set('advanceAmount', '٩٠')
            ->set('advanceInstallments', '3')
            ->call('giveAdvance')
            ->assertHasNoErrors()
            ->assertSet('advanceAmount', '')
            ->assertSet('advanceInstallments', '1')
            ->assertSee(['على 3 أقساط، القسط 30.00', '90.00']);

        $advance = $this->worker->advances()->sole();

        // Another worker's advance is not reachable from this page.
        $screen->call('startCancelling', $other->id)
            ->set('cancelReason', 'سُجّلت مرتين')
            ->call('cancelAdvance')
            ->assertNotFound();
        $this->assertFalse($other->fresh()?->isCancelled());

        Livewire::actingAs($this->accountant)->test(Editor::class, ['worker' => $this->worker])
            ->call('startCancelling', $advance->id)
            ->set('cancelReason', '')
            ->call('cancelAdvance')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'سُجّلت مرتين')
            ->call('cancelAdvance')
            ->assertHasNoErrors()
            ->assertSee('ملغاة: سُجّلت مرتين');

        $this->assertTrue($advance->fresh()?->isCancelled());
    }

    public function test_the_shift_shows_what_left_its_drawer(): void
    {
        $this->fromDrawer('80');

        Livewire::actingAs($this->shift->user->assignRole(DefaultRole::Cashier))->test(Current::class)
            ->assertSee(['سلفة أبو محمد', '80.00']);
    }
}
