<?php

namespace Tests\Feature;

use App\Enums\AdjustmentKind;
use App\Enums\AttendanceStatus;
use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Reports\Workers;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payroll;
use App\Models\PayrollAdvanceDeduction;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use App\Services\AdvanceService;
use App\Services\WorkerReportService;
use App\Support\ReportPeriod;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The workers report: attendance from the daily sheet with unrecorded days
 * apart, a payroll in the period its own period ends in, what was paid by
 * the day of its expense, and advances owed as the worker's page says.
 */
class WorkerReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Worker $baker;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->baker = Worker::factory()->create(['name' => 'محمود', 'started_on' => '2026-11-14']);
    }

    private function attend(Worker $worker, string $day, AttendanceStatus $status): void
    {
        Attendance::create(['worker_id' => $worker->id, 'work_day' => $day, 'status' => $status, 'recorded_by' => $this->owner->id]);
    }

    /** An approved (or paid) payroll with one line for the baker. */
    private function payroll(string $from, string $to, string $wage, string $advances = '0.00', bool $paid = false): Payroll
    {
        $net = bcsub($wage, $advances, 2);
        $payroll = Payroll::create([
            'frequency' => PayFrequency::Weekly, 'period_from' => $from, 'period_to' => $to,
            'status' => $paid ? PayrollStatus::Paid : PayrollStatus::Approved, 'total_net' => $net,
            'approved_by' => $this->owner->id, 'approved_at' => $to.' 20:00',
            'paid_at' => $paid ? $to.' 21:00' : null, 'paid_by' => $paid ? $this->owner->id : null, 'request_token' => (string) Str::uuid(),
        ]);
        $payroll->items()->create([
            'worker_id' => $this->baker->id, 'days_present' => 6, 'days_half' => 0, 'days_leave' => 0, 'days_absent' => 1, 'days_unrecorded' => 0,
            'hours' => '0', 'wage' => $wage, 'bonuses' => '0.00', 'deductions' => '0.00', 'advances' => $advances, 'net' => $net,
        ]);

        return $payroll;
    }

    private function report(string $from, string $to): array
    {
        return app(WorkerReportService::class)->report($this->owner, ReportPeriod::fromInput($from, $to));
    }

    public function test_attendance_comes_from_the_sheet_with_unrecorded_days_apart_and_today_not_yet_missing(): void
    {
        $this->attend($this->baker, '2026-11-14', AttendanceStatus::Present);
        $this->attend($this->baker, '2026-11-15', AttendanceStatus::Absent);
        $this->attend($this->baker, '2026-11-16', AttendanceStatus::HalfDay);
        $this->attend($this->baker, '2026-11-17', AttendanceStatus::Leave);
        // Nothing on the 13th (before he started) nor today, the 18th.
        $late = Worker::factory()->create(['name' => 'رامي', 'started_on' => '2026-11-16']);
        $stopped = Worker::factory()->create(['name' => 'متوقف', 'is_active' => false]);

        $rows = collect($this->report('2026-11-13', '2026-11-20')['workers'])->keyBy(fn (array $row): string => $row['worker']->name);

        $this->assertSame(['present' => 1, 'half' => 1, 'leave' => 1, 'absent' => 1, 'unrecorded' => 0], collect($rows['محمود'])->only(['present', 'half', 'leave', 'absent', 'unrecorded'])->all());
        $this->assertSame(2, $rows['رامي']['unrecorded'], 'the 16th and 17th: from his first day to yesterday');
        $this->assertFalse($rows->has('متوقف'), 'a stopped worker with nothing in the period is left out');
        $this->assertSame('محمود', $rows->keys()->first(), 'the most absent first');
    }

    public function test_payrolls_belong_to_where_their_period_ends_and_paid_follows_the_expense_day(): void
    {
        $inside = $this->payroll('2026-11-07', '2026-11-13', '600.00', paid: true);
        $this->payroll('2026-11-14', '2026-11-20', '650.00');
        $this->payroll('2026-10-31', '2026-11-06', '999.00');

        Expense::create([
            'expense_category_id' => ExpenseCategory::query()->where('is_payroll', true)->value('id'),
            'amount' => '600.00', 'spent_on' => '2026-11-14', 'method' => SupplierPaymentMethod::OtherCash,
            'payroll_id' => $inside->id, 'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(),
        ]);

        $report = $this->report('2026-11-07', '2026-11-13');

        $this->assertSame([$inside->id], array_map(fn (Payroll $payroll): int => $payroll->id, $report['payrolls']));
        $this->assertSame('600.00', $report['totals']['net']);
        $this->assertSame('0.00', $report['totals']['paid'], 'paid on the 14th, outside the period');
        $this->assertSame(['unpaid' => '1649.00', 'unpaid_count' => 2], collect($report['totals'])->only(['unpaid', 'unpaid_count'])->all());
        $this->assertSame('600.00', $this->report('2026-11-14', '2026-11-18')['totals']['paid']);
    }

    public function test_advances_given_and_owed_match_the_workers_page_and_cancelled_ones_count_for_nothing(): void
    {
        $advance = WorkerAdvance::create([
            'worker_id' => $this->baker->id, 'amount' => '300.00', 'installments' => 3, 'given_on' => '2026-11-14',
            'method' => SupplierPaymentMethod::OtherCash, 'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(),
        ]);
        WorkerAdvance::create([
            'worker_id' => $this->baker->id, 'amount' => '500.00', 'installments' => 1, 'given_on' => '2026-11-15',
            'method' => SupplierPaymentMethod::OtherCash, 'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(),
            'cancelled_at' => '2026-11-15 12:00', 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'سُجّلت خطأ',
        ]);
        $payroll = $this->payroll('2026-11-14', '2026-11-17', '400.00', advances: '100.00');
        PayrollAdvanceDeduction::create(['payroll_item_id' => $payroll->items->first()->id, 'worker_advance_id' => $advance->id, 'due' => '100.00', 'amount' => '100.00']);
        WorkerAdjustment::create(['worker_id' => $this->baker->id, 'kind' => AdjustmentKind::Bonus, 'amount' => '50.00', 'applies_on' => '2026-11-16', 'reason' => 'شغل الجمعة', 'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid()]);

        $report = $this->report('2026-11-14', '2026-11-18');
        [$row] = $report['workers'];

        $this->assertSame(['advances_back' => '100.00', 'net' => '300.00', 'advanced' => '300.00', 'owes' => '200.00'], collect($row)->only(['advances_back', 'net', 'advanced', 'owes'])->all());
        $this->assertSame(app(AdvanceService::class)->outstandingOf($this->baker), $row['owes']);
        $this->assertSame(['advanced' => '300.00', 'owed' => '200.00'], collect($report['totals'])->only(['advanced', 'owed'])->all());
        $this->assertCount(1, $report['adjustments']);
    }

    public function test_the_screen_and_its_print_page_show_the_report(): void
    {
        $this->attend($this->baker, '2026-11-17', AttendanceStatus::Absent);
        $this->payroll('2026-11-11', '2026-11-17', '650.00');

        Livewire::actingAs($this->owner)->test(Workers::class)
            ->set('from', '2026-11-17')->set('to', '2026-11-17')
            ->assertSee('الحضور')
            ->assertSee('محمود')
            ->assertSee('مسير أسبوعي')
            ->assertSee('مسير معتمد لم يُصرف بعد، صافيه');

        $this->actingAs($this->owner)
            ->get(route('reports.workers.print', ['from' => '2026-11-17', 'to' => '2026-11-17']))
            ->assertOk()
            ->assertSee('تقرير العمال')
            ->assertSee('650.00 شيكل');
    }

    public function test_only_who_may_see_reports_gets_it(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $this->actingAs($accountant)->get(route('reports.workers'))->assertForbidden();
        $this->actingAs($accountant)->get(route('reports.workers.print'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(WorkerReportService::class)->report($accountant, ReportPeriod::fromInput(null, null));
    }
}
