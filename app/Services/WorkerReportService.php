<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\PayrollAdvanceDeduction;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The workers over a period: who came, who did not, what their payrolls
 * came to, what was paid out, and what they owe in advances.
 *
 * - Attendance is read from the daily sheet, so it shows before any
 *   payroll is approved. A day not recorded is counted apart, never as an
 *   absence: from the worker's first day, up to yesterday (today's sheet
 *   may still be written).
 * - A payroll belongs to the period its own period ends in, whole; a
 *   cancelled one counts for nothing.
 * - What was paid out follows the day the payroll's expense was spent, so
 *   it matches the expenses and the cost per kilo.
 * - Advances by the day they were given, bonuses and deductions by the day
 *   they apply to; cancelled ones count for nothing. What a worker owes
 *   now is worked out as on the worker's own page.
 */
class WorkerReportService
{
    /**
     * @return array{
     *     workers: list<array{worker: Worker, present: int, half: int, leave: int, absent: int, unrecorded: int, wage: string, bonuses: string, deductions: string, advances_back: string, net: string, advanced: string, owes: string}>,
     *     payrolls: list<Payroll>,
     *     adjustments: list<WorkerAdjustment>,
     *     totals: array{net: string, paid: string, advanced: string, owed: string, unpaid: string, unpaid_count: int},
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $from = $period->from->toDateString();
        $to = $period->to->toDateString();
        // Today's sheet may still be written: only a finished day is missing.
        $lastDay = min($to, WorkDay::today()->subDay()->toDateString());
        $recordedDays = Attendance::query()
            ->whereBetween('work_day', [$from, $lastDay])
            ->selectRaw('worker_id, COUNT(*) AS days')
            ->groupBy('worker_id')
            ->toBase()
            ->pluck('days', 'worker_id');

        $attendance = Attendance::query()
            ->whereBetween('work_day', [$from, $to])
            ->selectRaw('worker_id, status, COUNT(*) AS days')
            ->groupBy('worker_id', 'status')
            ->toBase()
            ->get()
            ->groupBy('worker_id');

        $payrolls = Payroll::query()
            ->standing()
            ->whereBetween('period_to', [$from, $to])
            ->with('items')
            ->orderBy('period_to')
            ->orderBy('id')
            ->get();

        $advanced = WorkerAdvance::query()
            ->standing()
            ->whereBetween('given_on', [$from, $to])
            ->selectRaw('worker_id, SUM(amount) AS total')
            ->groupBy('worker_id')
            ->toBase()
            ->pluck('total', 'worker_id');

        $owes = $this->owed();

        $adjustments = WorkerAdjustment::query()
            ->standing()
            ->with('worker')
            ->whereBetween('applies_on', [$from, $to])
            ->orderBy('applies_on')
            ->orderBy('id')
            ->get();

        $items = $payrolls->flatMap(fn (Payroll $payroll): Collection => $payroll->items)->groupBy('worker_id');
        $ids = $attendance->keys()->merge($items->keys())->merge($advanced->keys())
            ->merge(array_keys(array_filter($owes, fn (string $owed): bool => bccomp($owed, '0', 2) !== 0)))
            ->unique();

        $money = fn ($value): string => bcadd((string) ($value ?? '0'), '0', 2);

        $workers = Worker::query()
            // Every active worker (a day with nothing recorded matters), and
            // a stopped one with anything in the period or owing.
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $ids->all()))
            ->orderBy('name')
            ->get()
            ->map(function (Worker $worker) use ($attendance, $recordedDays, $items, $advanced, $owes, $money, $from, $lastDay): array {
                $days = fn (AttendanceStatus $status): int => (int) ($attendance[$worker->id] ?? collect())->firstWhere('status', $status->value)?->days;
                $own = $items[$worker->id] ?? collect();
                $sum = fn (string $column): string => $own->reduce(fn (string $total, $item): string => bcadd($total, (string) $item->{$column}, 2), '0.00');
                $recorded = (int) ($recordedDays[$worker->id] ?? 0);
                $first = max($from, $worker->started_on->toDateString());
                $span = $first > $lastDay ? 0 : (int) Carbon::parse($first)->diffInDays(Carbon::parse($lastDay)) + 1;

                return [
                    'worker' => $worker,
                    'present' => $days(AttendanceStatus::Present),
                    'half' => $days(AttendanceStatus::HalfDay),
                    'leave' => $days(AttendanceStatus::Leave),
                    'absent' => $days(AttendanceStatus::Absent),
                    'unrecorded' => $worker->is_active ? max(0, $span - $recorded) : 0,
                    'wage' => $sum('wage'),
                    'bonuses' => $sum('bonuses'),
                    'deductions' => $sum('deductions'),
                    'advances_back' => $sum('advances'),
                    'net' => $sum('net'),
                    'advanced' => $money($advanced[$worker->id] ?? null),
                    'owes' => $owes[$worker->id] ?? '0.00',
                ];
            })
            ->sort(fn (array $one, array $other): int => [$other['absent'], $one['worker']->name] <=> [$one['absent'], $other['worker']->name])
            ->values()
            ->all();

        $unpaid = Payroll::query()->where('status', PayrollStatus::Approved)->get(['id', 'total_net']);
        $paid = Expense::query()
            ->standing()
            ->whereNotNull('payroll_id')
            ->whereBetween('spent_on', [$from, $to])
            ->sum('amount');

        return [
            'workers' => $workers,
            'payrolls' => $payrolls->all(),
            'adjustments' => $adjustments->all(),
            'totals' => [
                'net' => $payrolls->reduce(fn (string $total, Payroll $payroll): string => bcadd($total, $payroll->total_net, 2), '0.00'),
                'paid' => $money($paid),
                'advanced' => $money($advanced->sum()),
                'owed' => array_reduce($owes, fn (string $total, string $owed): string => bcadd($total, $owed, 2), '0.00'),
                'unpaid' => $unpaid->reduce(fn (string $total, Payroll $payroll): string => bcadd($total, $payroll->total_net, 2), '0.00'),
                'unpaid_count' => $unpaid->count(),
            ],
        ];
    }

    /**
     * What each worker owes now, as AdvanceService::outstandingOf() works
     * it out for one: standing advances, less what standing payrolls took
     * back from them.
     *
     * @return array<int, string> keyed by worker id
     */
    private function owed(): array
    {
        $given = WorkerAdvance::query()
            ->standing()
            ->selectRaw('worker_id, SUM(amount) AS total')
            ->groupBy('worker_id')
            ->toBase()
            ->pluck('total', 'worker_id');

        $taken = PayrollAdvanceDeduction::query()
            ->join('worker_advances', 'worker_advances.id', '=', 'payroll_advance_deductions.worker_advance_id')
            ->join('payroll_items', 'payroll_items.id', '=', 'payroll_advance_deductions.payroll_item_id')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_items.payroll_id')
            ->whereNull('worker_advances.cancelled_at')
            ->where('payrolls.status', '!=', PayrollStatus::Cancelled->value)
            ->selectRaw('worker_advances.worker_id, SUM(payroll_advance_deductions.amount) AS total')
            ->groupBy('worker_advances.worker_id')
            ->toBase()
            ->pluck('total', 'worker_id');

        $owed = [];

        foreach ($given as $workerId => $total) {
            $owed[(int) $workerId] = bcsub(bcadd((string) $total, '0', 2), bcadd((string) ($taken[$workerId] ?? '0'), '0', 2), 2);
        }

        return $owed;
    }
}
