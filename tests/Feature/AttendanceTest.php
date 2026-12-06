<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\AttendanceStatus;
use App\Enums\DefaultRole;
use App\Livewire\Attendance\Sheet;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\User;
use App\Models\Worker;
use App\Services\AttendanceService;
use App\Services\WorkerService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $monitor;

    private AttendanceService $attendance;

    private Worker $baker;

    private Worker $packer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-06 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $this->attendance = app(AttendanceService::class);

        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $workers = app(WorkerService::class);
        $hire = fn (string $name, string $type, string $wage) => $workers->create($owner, [
            'name' => $name, 'phone' => '', 'job' => 'خبّاز', 'started_on' => '2026-11-01',
            'pay_frequency' => 'weekly', 'wage_type' => $type, 'wage' => $wage,
        ]);

        $this->baker = $hire('أبو محمد', 'daily', '80');
        $this->packer = $hire('سامي', 'hourly', '10');
    }

    /**
     * @param  array<int, array{status?: string, hours?: string}>  $entries
     */
    private function record(string $day, array $entries, ?User $by = null): int
    {
        return $this->attendance->record($by ?? $this->monitor, $day, $entries);
    }

    public function test_a_day_is_recorded_with_hours_only_for_hourly_work(): void
    {
        $changed = $this->record('2026-12-06', [
            $this->baker->id => ['status' => 'present', 'hours' => '9'],
            $this->packer->id => ['status' => 'half_day', 'hours' => '٤٫٥'],
        ]);

        $this->assertSame(2, $changed);
        $this->assertSame([AttendanceStatus::Present, null], [$this->line($this->baker)->status, $this->line($this->baker)->hours]);
        $this->assertSame([AttendanceStatus::HalfDay, '4.50', $this->monitor->id], [$this->line($this->packer)->status, $this->line($this->packer)->hours, $this->line($this->packer)->recorded_by]);
    }

    public function test_leave_is_paid_and_absence_is_not(): void
    {
        $this->assertSame(['1', '0.5', '1', '0'], array_map(fn (AttendanceStatus $status): string => $status->paidShare(), AttendanceStatus::cases()));
    }

    private function line(Worker $worker, string $day = '2026-12-06'): Attendance
    {
        return Attendance::query()->where('worker_id', $worker->id)->where('work_day', $day)->sole();
    }

    public function test_hourly_work_needs_its_hours_and_a_day_off_has_none(): void
    {
        foreach (['', '0', '25', '3.333', 'abc'] as $hours) {
            try {
                $this->record('2026-12-06', [$this->packer->id => ['status' => 'present', 'hours' => $hours]]);
                $this->fail("Accepted the hours «{$hours}».");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey("entries.{$this->packer->id}.hours", $exception->errors());
            }
        }

        $this->record('2026-12-06', [$this->packer->id => ['status' => 'absent', 'hours' => '8']]);
        $this->assertNull($this->line($this->packer)->hours);
    }

    public function test_a_correction_replaces_the_line_and_the_log_shows_both(): void
    {
        $this->record('2026-12-05', [$this->baker->id => ['status' => 'present'], $this->packer->id => ['status' => 'present', 'hours' => '8']]);

        // The next day: the baker had been absent; the packer's line is sent again unchanged.
        $changed = $this->record('2026-12-05', [$this->baker->id => ['status' => 'absent'], $this->packer->id => ['status' => 'present', 'hours' => '8.00']]);

        $this->assertSame(1, $changed);
        $this->assertSame(2, Attendance::query()->count());
        $this->assertSame(AttendanceStatus::Absent, $this->line($this->baker, '2026-12-05')->status);

        $entries = Activity::where('description', ActivityDescription::AttendanceRecorded->value)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame(ActivityLogName::Workers->value, $entries[1]->log_name);

        $rows = collect((new ActivityEntry($entries[1]))->changes())->keyBy('label');
        $this->assertSame(['حاضر', 'غائب'], [$rows['أبو محمد']['old'], $rows['أبو محمد']['new']]);
        $this->assertSame('5 ديسمبر 2026', $rows['يوم العمل']['new']);
        $this->assertArrayNotHasKey('سامي', $rows->all());

        $this->assertSame(0, $this->record('2026-12-05', [$this->baker->id => ['status' => 'absent']]));
        $this->assertCount(2, Activity::where('description', ActivityDescription::AttendanceRecorded->value)->get());
    }

    public function test_a_day_not_come_and_a_wrong_sheet_are_refused(): void
    {
        $refusals = [
            'work_day' => fn () => $this->record('2026-12-07', [$this->baker->id => ['status' => 'present']]),
            'work_day ' => fn () => $this->record('2026-02-30', [$this->baker->id => ['status' => 'present']]),
            "entries.{$this->baker->id}.status" => fn () => $this->record('2026-12-06', [$this->baker->id => ['status' => 'sick']]),
            // Before they started, a worker is not on the sheet.
            'entries' => fn () => $this->record('2026-10-31', [$this->baker->id => ['status' => 'present']]),
        ];

        foreach ($refusals as $key => $refusal) {
            try {
                $refusal();
                $this->fail("Accepted a sheet that should fail on {$key}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(trim($key), $exception->errors());
            }
        }

        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_a_stopped_worker_leaves_new_days_but_keeps_recorded_ones(): void
    {
        $this->record('2026-12-05', [$this->baker->id => ['status' => 'present']]);
        $this->baker->update(['is_active' => false]);

        $this->assertSame(['أبو محمد', 'سامي'], $this->attendance->workersOn(now()->subDay()->toImmutable())->pluck('name')->all());
        $this->assertSame(['سامي'], $this->attendance->workersOn(now()->toImmutable())->pluck('name')->all());
    }

    public function test_only_who_records_attendance_does_it(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        try {
            $this->record('2026-12-06', [$this->baker->id => ['status' => 'present']], $cashier);
            $this->fail('A cashier recorded attendance.');
        } catch (AuthorizationException) {
        }

        $this->actingAs($cashier)->get(route('attendance'))->assertForbidden();
        $this->actingAs($this->monitor)->get(route('attendance'))->assertOk();
        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_the_sheet_starts_everyone_present_and_reopens_as_saved(): void
    {
        Livewire::actingAs($this->monitor)->test(Sheet::class)
            ->assertSet('day', '2026-12-06')
            ->assertSet("entries.{$this->baker->id}.status", 'present')
            ->set("entries.{$this->baker->id}.status", 'leave')
            ->call('save')
            ->assertHasErrors("entries.{$this->packer->id}.hours")
            ->set("entries.{$this->packer->id}.hours", '7')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('آخر حفظ');

        $this->assertSame(AttendanceStatus::Leave, $this->line($this->baker)->status);

        Livewire::actingAs($this->monitor)->withQueryParams(['day' => '2026-12-06'])->test(Sheet::class)
            ->assertSet("entries.{$this->baker->id}.status", 'leave')
            ->assertSet("entries.{$this->packer->id}.hours", '7')
            ->set('day', '2030-01-01')
            ->assertSet('day', '2026-12-06')
            ->set('day', '2026-12-01')
            ->assertSet("entries.{$this->baker->id}.status", 'present');
    }
}
