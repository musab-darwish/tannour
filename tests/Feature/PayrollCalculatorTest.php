<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Livewire\Payroll\Draft;
use App\Models\Attendance;
use App\Models\User;
use App\Models\Worker;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\PayrollCalculator;
use App\Support\PayrollLine;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PayrollCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private PayrollCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        // The Saturday after the week of 5 (Saturday) to 11 (Friday) December.
        $this->travelTo('2026-12-12 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->calculator = app(PayrollCalculator::class);
    }

    private function worker(string $name, string $type, string $amount, PayFrequency $frequency = PayFrequency::Weekly, string $startedOn = '2026-10-01'): Worker
    {
        $worker = Worker::factory()->create(['name' => $name, 'pay_frequency' => $frequency, 'started_on' => $startedOn]);
        $this->wage($worker, $type, $amount, $startedOn);

        return $worker;
    }

    private function wage(Worker $worker, string $type, string $amount, string $from): void
    {
        $worker->wages()->create(['type' => $type, 'amount' => $amount, 'starts_on' => $from, 'created_by' => $this->accountant->id]);
    }

    /**
     * @param  array<string, string>  $days  day => status, or "present:7.5" for hours
     */
    private function attend(Worker $worker, array $days): void
    {
        foreach ($days as $day => $status) {
            [$status, $hours] = [...explode(':', $status), null];
            Attendance::create(['worker_id' => $worker->id, 'work_day' => $day, 'status' => $status, 'hours' => $hours, 'recorded_by' => $this->accountant->id]);
        }
    }

    /**
     * @return array<string, PayrollLine> by worker name
     */
    private function week(PayFrequency $frequency = PayFrequency::Weekly): array
    {
        return $this->payroll($frequency, '2026-12-05', '2026-12-11');
    }

    /**
     * @return array<string, PayrollLine> by worker name
     */
    private function payroll(PayFrequency $frequency, string $from, string $to): array
    {
        $lines = $this->calculator->calculate($frequency, CarbonImmutable::parse($from), CarbonImmutable::parse($to));

        return collect($lines)->keyBy(fn (PayrollLine $line): string => $line->worker->name)->all();
    }

    public function test_a_daily_wage_pays_each_recorded_day_by_its_share(): void
    {
        $worker = $this->worker('أبو محمد', 'daily', '80');
        $this->attend($worker, [
            '2026-12-05' => 'present', '2026-12-06' => 'present', '2026-12-07' => 'present',
            '2026-12-08' => 'half_day', '2026-12-09' => 'leave', '2026-12-10' => 'absent',
        ]);

        $line = $this->week()['أبو محمد'];

        // 3 + 0.5 + 1 (leave is paid) days; the unrecorded Friday is not.
        $this->assertSame('360.00', $line->wage);
        $this->assertSame(['present' => 3, 'half_day' => 1, 'leave' => 1, 'absent' => 1], $line->days);
        $this->assertSame(['2026-12-11'], array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $line->unrecorded));
        $this->assertSame('360.00', $line->net);
    }

    public function test_each_day_is_paid_by_the_wage_of_that_day(): void
    {
        $worker = $this->worker('أبو محمد', 'daily', '80');
        $this->wage($worker, 'daily', '100', '2026-12-09');
        $this->attend($worker, array_fill_keys(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'], 'present'));

        $this->assertSame('360.00', $this->week()['أبو محمد']->wage);
    }

    public function test_an_hourly_wage_pays_the_hours_and_not_a_leave(): void
    {
        $worker = $this->worker('سامي', 'hourly', '12.50');
        $this->attend($worker, ['2026-12-05' => 'present:8', '2026-12-06' => 'half_day:4.5', '2026-12-07' => 'leave', '2026-12-08' => 'absent']);

        $line = $this->week()['سامي'];

        // 8 + 4.5 hours; the leave has no hours, so it is unpaid, and that is not a warning.
        $this->assertSame(['156.25', '12.50'], [$line->wage, $line->hours]);
        $this->assertSame([], $line->warnings);
    }

    public function test_a_weekly_wage_loses_only_recorded_absence(): void
    {
        $worker = $this->worker('خالد', 'weekly', '700');
        $this->attend($worker, ['2026-12-06' => 'absent', '2026-12-07' => 'half_day', '2026-12-08' => 'present']);

        // 700 ÷ 7 = 100 a day: the absence and half a day come off; unrecorded days are paid.
        $this->assertSame('550.00', $this->week()['خالد']->wage);
    }

    public function test_a_monthly_wage_is_exact_whatever_the_month(): void
    {
        $this->worker('منير', 'monthly', '3000', PayFrequency::Monthly);
        $this->assertSame('3000.00', $this->payroll(PayFrequency::Monthly, '2026-12-01', '2026-12-31')['منير']->wage);
        $this->assertSame('3000.00', $this->payroll(PayFrequency::Monthly, '2026-11-01', '2026-11-30')['منير']->wage);

        $this->attend(Worker::query()->where('name', 'منير')->sole(), ['2026-12-10' => 'absent']);

        // 3000 × 30 ÷ 31, rounded once at the end.
        $this->assertSame('2903.23', $this->payroll(PayFrequency::Monthly, '2026-12-01', '2026-12-31')['منير']->wage);
    }

    public function test_days_before_the_worker_started_are_not_paid(): void
    {
        $this->worker('جديد', 'weekly', '700', startedOn: '2026-12-09');

        $line = $this->week()['جديد'];

        $this->assertSame('300.00', $line->wage);
        $this->assertCount(3, $line->unrecorded);
    }

    public function test_deductions_and_bonuses_dated_in_the_period_count(): void
    {
        $worker = $this->worker('أبو محمد', 'weekly', '700');
        $adjustments = app(AdjustmentService::class);
        $add = fn (string $kind, string $amount, string $day) => $adjustments->record($this->accountant, $worker, ['kind' => $kind, 'amount' => $amount, 'applies_on' => $day, 'reason' => 'سبب واضح'], (string) Str::uuid());

        $add('bonus', '50', '2026-12-10');
        $add('deduction', '20', '2026-12-05');
        $add('deduction', '99', '2026-12-04');   // the week before
        $adjustments->cancel($this->accountant, $add('bonus', '500', '2026-12-08'), 'سُجّلت مرتين');

        $line = $this->week()['أبو محمد'];

        $this->assertSame(['50.00', '20.00', '730.00'], [$line->bonuses, $line->deductions, $line->net]);
        $this->assertCount(2, $line->adjustments);
    }

    public function test_advances_give_one_installment_oldest_first_as_far_as_the_pay_allows(): void
    {
        $worker = $this->worker('أبو محمد', 'daily', '100');
        $this->attend($worker, ['2026-12-05' => 'present', '2026-12-06' => 'present', '2026-12-07' => 'present']);
        $advances = app(AdvanceService::class);
        $give = fn (string $amount, string $installments, string $day) => $advances->give($this->accountant, $worker, ['amount' => $amount, 'installments' => $installments, 'given_on' => $day, 'method' => 'other_cash'], (string) Str::uuid());

        $older = $give('300', '3', '2026-11-20');           // 100 due
        $newer = $give('500', '1', '2026-12-08');           // 500 due, given in the period
        $give('50', '1', '2026-12-12');                     // after the period: not yet
        $advances->cancel($this->accountant, $give('70', '1', '2026-12-01'), 'سُجّلت مرتين');

        $line = $this->week()['أبو محمد'];

        $this->assertSame([[$older->id, '100.00', '100.00'], [$newer->id, '500.00', '200.00']], array_map(
            fn (array $installment): array => [$installment['advance']->id, $installment['due'], $installment['taken']],
            $line->advances,
        ));
        $this->assertSame(['300.00', '0.00'], [$line->advancesTaken, $line->net]);
        $this->assertStringContainsString('300.00', $line->warnings[0]);
    }

    public function test_deductions_larger_than_the_pay_leave_it_negative_and_take_no_advance(): void
    {
        $worker = $this->worker('أبو محمد', 'daily', '100');
        $this->attend($worker, ['2026-12-05' => 'present']);
        app(AdjustmentService::class)->record($this->accountant, $worker, ['kind' => 'deduction', 'amount' => '150', 'applies_on' => '2026-12-06', 'reason' => 'كسر الفرن'], (string) Str::uuid());
        app(AdvanceService::class)->give($this->accountant, $worker, ['amount' => '30', 'installments' => '1', 'given_on' => '2026-12-01', 'method' => 'other_cash'], (string) Str::uuid());

        $line = $this->week()['أبو محمد'];

        $this->assertTrue($line->isNegative());
        $this->assertSame(['-50.00', '0.00'], [$line->net, $line->advancesTaken]);
        $this->assertStringContainsString('الخصومات أكبر', $line->warnings[0]);
    }

    public function test_who_is_in_the_payroll(): void
    {
        $this->worker('أسبوعي', 'daily', '80');
        $this->worker('شهري', 'monthly', '3000', PayFrequency::Monthly);
        $this->worker('لم يبدأ', 'daily', '80', startedOn: '2026-12-12');
        $this->worker('موقوف بلا أيام', 'daily', '80')->update(['is_active' => false]);
        $stopped = $this->worker('موقوف له أيام', 'daily', '80');
        $this->attend($stopped, ['2026-12-05' => 'present']);
        $stopped->update(['is_active' => false]);

        $this->assertSame(['أسبوعي', 'موقوف له أيام'], array_keys($this->week()));
        $this->assertSame('80.00', $this->week()['موقوف له أيام']->wage);
    }

    public function test_a_period_is_checked_and_suggested(): void
    {
        foreach ([['2026-12-11', '2026-12-05'], ['2026-12-01', '2027-01-01']] as [$from, $to]) {
            try {
                $this->payroll(PayFrequency::Weekly, $from, $to);
                $this->fail("Accepted {$from} to {$to}");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('period', $exception->errors());
            }
        }

        $this->assertCount(0, $this->payroll(PayFrequency::Monthly, '2026-12-01', '2026-12-31'));

        $period = fn (PayFrequency $frequency, string $day): array => array_map(
            fn (CarbonImmutable $date): string => $date->toDateString(),
            $this->calculator->periodAround($frequency, CarbonImmutable::parse($day)),
        );

        $this->assertSame(['from' => '2026-12-05', 'to' => '2026-12-11'], $period(PayFrequency::Weekly, '2026-12-09'));
        $this->assertSame(['from' => '2026-12-12', 'to' => '2026-12-18'], $period(PayFrequency::Weekly, '2026-12-12'));
        $this->assertSame(['from' => '2027-02-01', 'to' => '2027-02-28'], $period(PayFrequency::Monthly, '2027-02-14'));
        $this->assertSame(['from' => '2026-12-09', 'to' => '2026-12-09'], $period(PayFrequency::Daily, '2026-12-09'));
    }

    public function test_the_draft_screen_shows_the_period_and_moves_between_periods(): void
    {
        $worker = $this->worker('أبو محمد', 'daily', '80');
        $this->attend($worker, ['2026-12-05' => 'present', '2026-12-06' => 'absent']);

        Livewire::actingAs($this->accountant)->test(Draft::class)
            ->assertSet('from', '2026-12-12')
            ->assertSet('to', '2026-12-18')
            ->assertSee('الفترة لم تنتهِ بعد')
            ->call('shift', -1)
            ->assertSet('from', '2026-12-05')
            ->assertSee(['أبو محمد', 'حاضر 1، غائب 1', '80.00', '5 أيام بلا حضور مسجل'])
            ->set('frequency', 'monthly')
            ->assertSet('from', '2026-12-01')
            ->assertSee('لا عمال بهذه الدورية')
            ->set('frequency', 'weekly')
            ->set('from', '2026-12-11')
            ->set('to', '2026-12-05')
            ->assertSee('الفترة من يوم حتى يوم');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->actingAs($cashier)->get(route('payroll.draft'))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('payroll.draft', ['frequency' => 'weekly', 'from' => '2026-12-05', 'to' => '2026-12-11']))
            ->assertOk()
            ->assertSee('أبو محمد');
    }
}
