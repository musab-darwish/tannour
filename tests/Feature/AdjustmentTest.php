<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\AdjustmentKind;
use App\Enums\DefaultRole;
use App\Livewire\Workers\Editor;
use App\Models\Activity;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Services\AdjustmentService;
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

class AdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private AdjustmentService $adjustments;

    private Worker $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->adjustments = app(AdjustmentService::class);
        $this->worker = Worker::factory()->create(['name' => 'أبو محمد', 'started_on' => '2026-10-01']);
    }

    /**
     * @param  array<string, string>  $input
     */
    private function record(array $input = [], ?string $token = null, ?User $by = null, ?Worker $worker = null): WorkerAdjustment
    {
        return $this->adjustments->record($by ?? $this->accountant, $worker ?? $this->worker, [
            'kind' => 'deduction',
            'amount' => '25',
            'applies_on' => '2026-12-08',
            'reason' => 'كسر صينية',
            ...$input,
        ], $token ?? (string) Str::uuid());
    }

    public function test_a_deduction_and_a_bonus_are_recorded_with_their_day_and_reason(): void
    {
        $deduction = $this->record(['amount' => '٢٥٫٥', 'reason' => '  كسر   صينية ']);
        $bonus = $this->record(['kind' => 'bonus', 'amount' => '100', 'applies_on' => '2026-12-10', 'reason' => 'مكافأة العيد']);

        $this->assertSame([AdjustmentKind::Deduction, '25.50', '2026-12-08', 'كسر صينية'], [
            $deduction->kind, $deduction->amount, $deduction->applies_on->toDateString(), $deduction->reason,
        ]);
        $this->assertSame([AdjustmentKind::Bonus, '100.00'], [$bonus->kind, $bonus->amount]);
        $this->assertSame(2, $this->worker->adjustments()->standing()->count());
    }

    public function test_wrong_input_is_refused(): void
    {
        $cases = [
            [['kind' => 'fine'], 'kind'],
            [['amount' => '0'], 'amount'],
            [['amount' => '1.234'], 'amount'],
            [['applies_on' => '2026-12-11'], 'applies_on'],
            [['applies_on' => '2026-09-30'], 'applies_on'],
            [['applies_on' => '10/12/2026'], 'applies_on'],
            [['reason' => ''], 'reason'],
            [['reason' => 'خطأ'], 'reason'],
        ];

        foreach ($cases as [$input, $field]) {
            try {
                $this->record($input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors(), json_encode($input));
            }
        }

        try {
            $this->record(worker: Worker::factory()->create(['is_active' => false]));
            $this->fail('A stopped worker got a deduction.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('موقوف', $exception->errors()['amount'][0]);
        }

        $this->assertSame(0, WorkerAdjustment::query()->count());
    }

    public function test_the_same_request_records_once_and_nothing_changes_it(): void
    {
        $token = (string) Str::uuid();
        $first = $this->record(token: $token);

        $this->assertTrue($first->is($this->record(token: $token)));
        $this->assertSame(1, WorkerAdjustment::query()->count());

        foreach ([fn () => $first->update(['amount' => '1']), fn () => $first->delete()] as $change) {
            try {
                $change();
                $this->fail('The model changed an adjustment.');
            } catch (LogicException) {
            }
        }

        foreach ([fn () => DB::table('worker_adjustments')->update(['kind' => 'bonus']), fn () => DB::table('worker_adjustments')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to an adjustment.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('worker_adjustments: an adjustment cannot', $exception->getMessage());
            }
        }
    }

    public function test_a_wrong_one_is_cancelled_once_with_its_reason(): void
    {
        $adjustment = $this->record();

        try {
            $this->adjustments->cancel($this->accountant, $adjustment, 'خطأ');
            $this->fail('Cancelled without a real reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->adjustments->cancel($this->accountant, $adjustment, 'سُجّل للعامل الخطأ');

        $this->assertSame(['سُجّل للعامل الخطأ', $this->accountant->id], [$adjustment->fresh()?->cancelled_reason, $adjustment->fresh()?->cancelled_by]);
        $this->assertSame(0, $this->worker->adjustments()->standing()->count());

        try {
            $this->adjustments->cancel($this->accountant, $adjustment, 'مرة ثانية');
            $this->fail('Cancelled twice.');
        } catch (ValidationException) {
        }

        try {
            DB::table('worker_adjustments')->where('id', $adjustment->id)->update(['cancelled_reason' => 'سبب آخر']);
            $this->fail('The database changed a cancelled adjustment.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('only be cancelled once', $exception->getMessage());
        }
    }

    public function test_only_who_manages_payroll_records_and_cancels(): void
    {
        $adjustment = $this->record();
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        foreach ([
            fn () => $this->record(by: $cashier),
            fn () => $this->adjustments->cancel($cashier, $adjustment, 'سُجّل للعامل الخطأ'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A cashier changed deductions.');
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame(1, WorkerAdjustment::query()->count());
        $this->assertFalse($adjustment->fresh()?->isCancelled());
    }

    public function test_the_log_tells_what_and_why(): void
    {
        $bonus = $this->record(['kind' => 'bonus', 'amount' => '100', 'reason' => 'مكافأة العيد']);
        $this->adjustments->cancel($this->accountant, $bonus, 'سُجّلت مرتين');

        $recorded = Activity::where('description', ActivityDescription::AdjustmentRecorded->value)->sole();
        $entry = new ActivityEntry($recorded);
        $rows = collect($entry->changes())->keyBy('label');

        $this->assertSame(ActivityLogName::Workers->value, $recorded->log_name);
        $this->assertSame('مكافأة أبو محمد', $entry->subjectName());
        $this->assertSame(['مكافأة', '100.00 ₪', '8 ديسمبر 2026', 'مكافأة العيد'], [
            $rows['النوع']['new'], $rows['المبلغ']['new'], $rows['التاريخ']['new'], $rows['السبب']['new'],
        ]);
        $this->assertSame(ActivityLogName::Workers->value, Activity::where('description', ActivityDescription::AdjustmentCancelled->value)->sole()->log_name);
    }

    public function test_the_worker_screen_records_shows_and_cancels(): void
    {
        $other = $this->record(worker: Worker::factory()->create());

        $screen = Livewire::actingAs($this->accountant)->test(Editor::class, ['worker' => $this->worker])
            ->assertSet('adjustmentKind', 'deduction')
            ->assertSet('adjustmentOn', '2026-12-10')
            ->set('adjustmentAmount', '50')
            ->set('adjustmentReason', '')
            ->call('recordAdjustment')
            ->assertHasErrors('adjustmentReason')
            ->set('adjustmentKind', 'bonus')
            ->set('adjustmentReason', 'مكافأة العيد')
            ->call('recordAdjustment')
            ->assertHasNoErrors()
            ->assertSet('adjustmentAmount', '')
            ->assertSet('adjustmentReason', '')
            ->assertSee(['مكافأة العيد', '50.00']);

        $bonus = $this->worker->adjustments()->sole();
        $this->assertSame(AdjustmentKind::Bonus, $bonus->kind);

        // Another worker's is not reachable from this page.
        $screen->call('startCancellingAdjustment', $other->id)
            ->set('cancelReason', 'سُجّل للعامل الخطأ')
            ->call('cancelAdjustment')
            ->assertNotFound();
        $this->assertFalse($other->fresh()?->isCancelled());

        Livewire::actingAs($this->accountant)->test(Editor::class, ['worker' => $this->worker])
            ->call('startCancellingAdjustment', $bonus->id)
            ->set('cancelReason', 'سُجّلت مرتين')
            ->call('cancelAdjustment')
            ->assertHasNoErrors()
            ->assertSee('ملغى: سُجّلت مرتين');

        $this->assertTrue($bonus->fresh()?->isCancelled());
    }
}
