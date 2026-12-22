<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Livewire\Attendance\Sheet;
use App\Livewire\Payroll\Show;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\Payroll;
use App\Models\User;
use App\Models\Worker;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use App\Services\WorkerService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An approved payroll locks its workers' days, and cancelling it opens them.
 */
class PayrollLockTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private Worker $worker;

    private Worker $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-12 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->worker = $this->worker('أبو محمد', PayFrequency::Weekly);
        $this->other = $this->worker('خالد', PayFrequency::Monthly);
    }

    private function worker(string $name, PayFrequency $frequency): Worker
    {
        $worker = Worker::factory()->create(['name' => $name, 'pay_frequency' => $frequency, 'started_on' => '2026-10-01']);
        $worker->wages()->create(['type' => 'daily', 'amount' => '100', 'starts_on' => '2026-10-01', 'created_by' => $this->owner->id]);

        return $worker;
    }

    /** The week of 5 to 11 December, approved with one day present. */
    private function approved(): Payroll
    {
        Attendance::create(['worker_id' => $this->worker->id, 'work_day' => '2026-12-06', 'status' => 'present', 'recorded_by' => $this->owner->id]);

        return app(PayrollService::class)->approve($this->owner, 'weekly', '2026-12-05', '2026-12-11', (string) Str::uuid());
    }

    private function cancel(Payroll $payroll, ?User $by = null, string $reason = 'حضور سُجّل خطأ'): Payroll
    {
        return app(PayrollService::class)->cancel($by ?? $this->owner, $payroll, $reason);
    }

    /**
     * @param  array<int, string>  $statuses  by worker id
     */
    private function attendance(string $day, array $statuses): int
    {
        return app(AttendanceService::class)->record($this->owner, $day, array_map(fn (string $status): array => ['status' => $status], $statuses));
    }

    private function assertRefused(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected a refusal on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    public function test_a_day_in_an_approved_payroll_keeps_its_attendance_until_the_payroll_is_cancelled(): void
    {
        $payroll = $this->approved();

        // His day, as saved, may come back unchanged; changed, the whole sheet is refused.
        $this->assertSame(0, $this->attendance('2026-12-06', [$this->worker->id => 'present']));
        $this->assertRefused("entries.{$this->worker->id}.status", fn () => $this->attendance('2026-12-06', [$this->worker->id => 'absent', $this->other->id => 'present']));
        $this->assertRefused("entries.{$this->worker->id}.status", fn () => $this->attendance('2026-12-08', [$this->worker->id => 'present']));
        $this->assertSame(0, Attendance::where('worker_id', $this->other->id)->count());

        // A worker outside the payroll, and a day after it, stay open.
        $this->assertSame(1, $this->attendance('2026-12-06', [$this->other->id => 'leave']));
        $this->assertSame(1, $this->attendance('2026-12-12', [$this->worker->id => 'present']));

        $this->cancel($payroll);

        $this->assertSame(1, $this->attendance('2026-12-06', [$this->worker->id => 'absent']));
    }

    public function test_the_sheet_shows_a_locked_worker_as_saved_and_leaves_him_out(): void
    {
        $this->approved();

        Livewire::actingAs($this->owner)->test(Sheet::class, ['day' => '2026-12-08'])
            ->assertSee('في مسير معتمد')
            ->assertSee('بلا حضور مسجل')
            ->assertSet('entries', [$this->other->id => ['status' => 'present', 'hours' => '']])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$this->other->id], Attendance::where('work_day', '2026-12-08')->pluck('worker_id')->all());
    }

    public function test_a_new_wage_starts_after_the_last_approved_payroll_and_the_start_day_stays(): void
    {
        $payroll = $this->approved();
        $workers = app(WorkerService::class);

        $this->assertRefused('wage_from', fn () => $workers->setWage($this->owner, $this->worker, 'daily', '120', '2026-12-11'));
        $this->assertSame('2026-12-12', $workers->setWage($this->owner, $this->worker, 'daily', '120', '2026-12-12')->starts_on->toDateString());

        $input = ['name' => 'أبو محمد', 'phone' => '', 'job' => $this->worker->job, 'started_on' => '2026-10-01', 'pay_frequency' => 'weekly'];
        $this->assertRefused('started_on', fn () => $workers->update($this->owner, $this->worker, [...$input, 'started_on' => '2026-10-02']));
        $this->assertSame('أبو محمد الخباز', $workers->update($this->owner, $this->worker, [...$input, 'name' => 'أبو محمد الخباز'])->name);

        $this->cancel($payroll);

        $this->assertSame('2026-12-10', $workers->setWage($this->owner, $this->worker, 'daily', '110', '2026-12-10')->starts_on->toDateString());
    }

    public function test_deductions_and_advances_a_payroll_took_in_wait_for_it_to_be_cancelled(): void
    {
        $adjustments = app(AdjustmentService::class);
        $advances = app(AdvanceService::class);
        $bonus = $adjustments->record($this->owner, $this->worker, ['kind' => 'bonus', 'amount' => '40', 'applies_on' => '2026-12-07', 'reason' => 'شغل إضافي'], (string) Str::uuid());
        $advance = $advances->give($this->owner, $this->worker, ['amount' => '90', 'installments' => '3', 'given_on' => '2026-11-20', 'method' => 'other_cash'], (string) Str::uuid());
        $payroll = $this->approved();
        $this->assertSame('60.00', $advances->outstandingOf($this->worker));

        $this->assertRefused('applies_on', fn () => $adjustments->record($this->owner, $this->worker, ['kind' => 'deduction', 'amount' => '10', 'applies_on' => '2026-12-09', 'reason' => 'تأخر ساعة'], (string) Str::uuid()));
        $this->assertRefused('reason', fn () => $adjustments->cancel($this->owner, $bonus, 'سُجّلت خطأ'));
        $this->assertRefused('reason', fn () => $advances->cancel($this->owner, $advance, 'سُجّلت خطأ'));

        $this->cancel($payroll);

        // What it took from the advance is owed again, and both can be cancelled now.
        $this->assertSame('90.00', $advances->outstandingOf($this->worker));
        $this->assertNotNull($adjustments->cancel($this->owner, $bonus, 'سُجّلت خطأ')->cancelled_at);
        $this->assertNotNull($advances->cancel($this->owner, $advance, 'سُجّلت خطأ')->cancelled_at);
    }

    public function test_cancelling_a_payroll_needs_a_reason_the_permission_and_happens_once(): void
    {
        $payroll = $this->approved();

        $this->assertRefused('reason', fn () => $this->cancel($payroll, reason: 'خطأ'));

        try {
            $this->cancel($payroll, $this->accountant);
            $this->fail('The accountant may not cancel a payroll.');
        } catch (AuthorizationException) {
        }

        $cancelled = $this->cancel($payroll);
        $this->assertSame([PayrollStatus::Cancelled, $this->owner->id, 'حضور سُجّل خطأ'], [$cancelled->status, $cancelled->cancelled_by, $cancelled->cancelled_reason]);
        $this->assertRefused('reason', fn () => $this->cancel($payroll));

        $log = Activity::where('description', ActivityDescription::PayrollCancelled->value)->sole();
        $rows = collect((new ActivityEntry($log))->changes())->keyBy('label');
        $this->assertSame(['حضور سُجّل خطأ', '100.00 ₪'], [$rows['السبب']['new'], $rows['الإجمالي']['new']]);

        // The period can be approved again, with the correction in it.
        Attendance::where('worker_id', $this->worker->id)->update(['status' => 'half_day']);
        $again = app(PayrollService::class)->approve($this->owner, 'weekly', '2026-12-05', '2026-12-11', (string) Str::uuid());
        $this->assertSame('50.00', $again->total_net);
    }

    public function test_the_payroll_screen_cancels_with_a_reason(): void
    {
        $payroll = $this->approved();

        Livewire::actingAs($this->accountant)->test(Show::class, ['payroll' => $payroll])
            ->assertDontSee('إلغاء المسير');

        Livewire::actingAs($this->owner)->test(Show::class, ['payroll' => $payroll])
            ->call('startCancelling')
            ->set('cancelReason', 'خطأ')
            ->call('cancel')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'حضور سُجّل خطأ')
            ->call('cancel')
            ->assertHasNoErrors()
            ->assertSet('cancelling', false)
            ->assertSee('السبب: حضور سُجّل خطأ')
            ->assertDontSee('تأكيد الإلغاء');

        $this->assertSame(PayrollStatus::Cancelled, $payroll->fresh()?->status);
    }
}
