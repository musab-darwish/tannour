<?php

namespace App\Support;

use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use Carbon\CarbonImmutable;

/**
 * One worker's pay for a period, as PayrollCalculator works it out.
 *
 * net = wage + bonuses − deductions − advances
 */
final readonly class PayrollLine
{
    /**
     * @param  array{present: int, half_day: int, leave: int, absent: int}  $days  recorded days by status
     * @param  list<CarbonImmutable>  $unrecorded  days with no attendance: unpaid on a daily or hourly wage, paid on a weekly or monthly one
     * @param  list<WorkerAdjustment>  $adjustments  the standing deductions and bonuses dated in the period
     * @param  list<array{advance: WorkerAdvance, due: string, taken: string}>  $advances  installments due now, and what the pay could take
     * @param  list<string>  $warnings  what the accountant should look at before approving
     */
    public function __construct(
        public Worker $worker,
        public array $days,
        public string $hours,
        public array $unrecorded,
        public string $wage,
        public string $bonuses,
        public string $deductions,
        public array $adjustments,
        public array $advances,
        public string $advancesTaken,
        public string $net,
        public array $warnings,
    ) {}

    /** Deductions larger than the pay: it cannot be approved as it is. */
    public function isNegative(): bool
    {
        return bccomp($this->net, '0', 2) < 0;
    }
}
