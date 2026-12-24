<?php

namespace App\Services;

use App\Enums\AdjustmentKind;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\WageType;
use App\Models\Attendance;
use App\Models\PayrollAdvanceDeduction;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use App\Support\Arabic;
use App\Support\Money;
use App\Support\PayrollLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Works out what each worker is owed for a period, from the attendance,
 * the wage of each day, the deductions and bonuses, and the advances.
 * It writes nothing: a draft payroll is worked out again each time it is
 * looked at, so a corrected attendance shows at once.
 *
 * Each day is paid by the wage of that day, so a raise counts from its
 * day on:
 * - daily: the wage × the day's share (present 1, half 0.5, leave 1, absent 0)
 * - hourly: the wage × the hours recorded (a leave has none: unpaid)
 * - weekly: the wage ÷ 7 × the share
 * - monthly: the wage ÷ the days of that month × the share, so a full
 *   month with no absence is the wage exactly
 *
 * A day with no attendance recorded is unpaid on a daily or hourly wage
 * and paid on a weekly or monthly one: only a recorded absence takes a
 * day off a fixed wage (days the bakery is closed are not recorded).
 *
 * Each advance gives one installment per payroll, oldest advance first,
 * as far as the pay allows; what the pay could not take stays owed and
 * is due with the next installment.
 */
class PayrollCalculator
{
    /** The longest period one payroll covers. */
    public const int MAX_DAYS = 31;

    /**
     * The period a payroll of this frequency would cover around a day: the
     * week from Saturday to Friday, the calendar month, or the day itself.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public function periodAround(PayFrequency $frequency, CarbonImmutable $day): array
    {
        return match ($frequency) {
            PayFrequency::Weekly => ['from' => $day->startOfWeek(CarbonImmutable::SATURDAY)->startOfDay(), 'to' => $day->endOfWeek(CarbonImmutable::FRIDAY)->startOfDay()],
            PayFrequency::Monthly => ['from' => $day->startOfMonth()->startOfDay(), 'to' => $day->endOfMonth()->startOfDay()],
            PayFrequency::Daily => ['from' => $day->startOfDay(), 'to' => $day->startOfDay()],
        };
    }

    /**
     * Every worker paid at this frequency who has something in the period:
     * those working, and a stopped one who still has days, deductions or
     * bonuses in it (his last pay).
     *
     * @return list<PayrollLine>
     */
    public function calculate(PayFrequency $frequency, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        if ($from->isAfter($to) || $from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['period' => 'الفترة من يوم حتى يوم بعده أو مثله، ولا تزيد على '.self::MAX_DAYS.' يوماً.']);
        }

        $inPeriod = fn (string $column): \Closure => fn (Builder|HasMany $query) => $query->whereBetween($column, [$from->toDateString(), $to->toDateString()]);

        $workers = Worker::query()
            ->where('pay_frequency', $frequency)
            ->where('started_on', '<=', $to->toDateString())
            ->where(fn (Builder $query) => $query
                ->where('is_active', true)
                ->orWhereHas('attendances', $inPeriod('work_day'))
                ->orWhereHas('adjustments', fn (Builder $adjustments) => $inPeriod('applies_on')($adjustments->whereNull('cancelled_at'))))
            ->with([
                'wages',
                'attendances' => $inPeriod('work_day'),
                'adjustments' => fn (HasMany $query) => $inPeriod('applies_on')($query->whereNull('cancelled_at')->orderBy('applies_on')->orderBy('id')),
                'advances' => fn (HasMany $query) => $query->whereNull('cancelled_at')->where('given_on', '<=', $to->toDateString())->orderBy('given_on')->orderBy('id'),
            ])
            ->orderBy('name')
            ->get();

        return $workers->map(fn (Worker $worker): PayrollLine => $this->lineFor($worker, $from, $to))->values()->all();
    }

    private function lineFor(Worker $worker, CarbonImmutable $from, CarbonImmutable $to): PayrollLine
    {
        $attendance = $worker->attendances->keyBy(fn (Attendance $day): string => $day->work_day->toDateString());
        $days = ['present' => 0, 'half_day' => 0, 'leave' => 0, 'absent' => 0];
        $hours = '0';
        $unrecorded = [];
        $warnings = [];
        $wage = '0';
        $withoutWage = 0;

        $first = $worker->started_on->isAfter($from) ? $worker->started_on->startOfDay() : $from;

        for ($day = $first; ! $day->isAfter($to); $day = $day->addDay()) {
            $dayWage = $worker->wageOn($day);
            $record = $attendance->get($day->toDateString());

            if ($record !== null) {
                $days[$record->status->value]++;
            } else {
                $unrecorded[] = $day;
            }

            if ($dayWage === null) {
                $withoutWage++;

                continue;
            }

            // An hourly wage pays the hours worked: a leave has none, so it is unpaid.
            if ($dayWage->type === WageType::Hourly) {
                $worked = $record !== null && $record->status->isWorked() ? (string) $record->hours : '0';
                $hours = bcadd($hours, $worked, 2);
                $wage = bcadd($wage, bcmul($dayWage->amount, $worked, 6), 6);

                continue;
            }

            $rate = match ($dayWage->type) {
                WageType::Daily => $dayWage->amount,
                WageType::Weekly => bcdiv($dayWage->amount, '7', 6),
                WageType::Monthly => bcdiv($dayWage->amount, (string) $day->daysInMonth, 6),
            };

            // Unrecorded: unpaid by the day, paid on a fixed wage.
            $share = $record?->status->paidShare() ?? ($dayWage->type === WageType::Daily ? '0' : '1');
            $wage = bcadd($wage, bcmul($rate, $share, 6), 6);
        }

        if ($withoutWage > 0) {
            $warnings[] = Arabic::count($withoutWage, 'يوم واحد بلا أجر محدد لم يُحسب', 'يومان بلا أجر محدد لم يُحسبا', 'أيام بلا أجر محدد لم تُحسب', 'يوماً بلا أجر محدد لم يُحسب').'.';
        }

        $wage = bcround($wage, 2);
        $bonuses = $this->sum($worker, AdjustmentKind::Bonus);
        $deductions = $this->sum($worker, AdjustmentKind::Deduction);
        $beforeAdvances = bcsub(bcadd($wage, $bonuses, 2), $deductions, 2);

        if (bccomp($beforeAdvances, '0', 2) < 0) {
            $warnings[] = 'الخصومات أكبر من الأجر والمكافآت. عدّلها قبل الاعتماد.';
        }

        // The oldest advance first, as far as the pay allows.
        $left = bccomp($beforeAdvances, '0', 2) > 0 ? $beforeAdvances : '0.00';
        $advances = [];

        foreach ($worker->advances as $advance) {
            $due = $this->dueNow($advance);

            if (bccomp($due, '0', 2) <= 0) {
                continue;
            }

            $taken = bccomp($due, $left, 2) > 0 ? $left : $due;
            $left = bcsub($left, $taken, 2);
            $advances[] = ['advance' => $advance, 'due' => $due, 'taken' => $taken];

            if (bccomp($taken, $due, 2) < 0) {
                $warnings[] = 'قسط سلفة '.Money::display($advance->amount).' لم يُخصم كله: يبقى '.Money::display(bcsub($due, $taken, 2)).' للمسير التالي.';
            }
        }

        $advancesTaken = array_reduce($advances, fn (string $total, array $line): string => bcadd($total, $line['taken'], 2), '0.00');

        return new PayrollLine(
            worker: $worker,
            days: $days,
            hours: $hours,
            unrecorded: $unrecorded,
            wage: $wage,
            bonuses: $bonuses,
            deductions: $deductions,
            adjustments: $worker->adjustments->values()->all(),
            advances: $advances,
            advancesTaken: $advancesTaken,
            net: bcsub($beforeAdvances, $advancesTaken, 2),
            warnings: $warnings,
        );
    }

    private function sum(Worker $worker, AdjustmentKind $kind): string
    {
        return $worker->adjustments
            ->filter(fn (WorkerAdjustment $adjustment): bool => $adjustment->kind === $kind)
            ->reduce(fn (string $total, WorkerAdjustment $adjustment): string => bcadd($total, $adjustment->amount, 2), '0.00');
    }

    /**
     * What this payroll should take back from an advance: the installments
     * due so far (one more than the payrolls it was in) less what was
     * taken, never more than is still owed.
     */
    private function dueNow(WorkerAdvance $advance): string
    {
        ['payrolls' => $payrolls, 'taken' => $taken] = $this->advanceHistory($advance);

        $owed = bcsub($advance->amount, $taken, 2);
        $installments = array_slice($advance->installmentAmounts(), 0, $payrolls + 1);
        $dueSoFar = array_reduce($installments, fn (string $total, string $installment): string => bcadd($total, $installment, 2), '0.00');
        $due = bcsub($dueSoFar, $taken, 2);

        return bccomp($due, $owed, 2) > 0 ? $owed : $due;
    }

    /**
     * How many payrolls (approved, not cancelled) an advance was in, and
     * what they took from it.
     *
     * @return array{payrolls: int, taken: string}
     */
    private function advanceHistory(WorkerAdvance $advance): array
    {
        $deductions = PayrollAdvanceDeduction::query()
            ->where('worker_advance_id', $advance->id)
            ->whereHas('item.payroll', fn (Builder $payroll) => $payroll->where('status', '!=', PayrollStatus::Cancelled))
            ->pluck('amount');

        return [
            'payrolls' => $deductions->count(),
            'taken' => $deductions->reduce(fn (string $total, string $amount): string => bcadd($total, $amount, 2), '0.00'),
        ];
    }
}
