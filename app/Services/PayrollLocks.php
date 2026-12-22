<?php

namespace App\Services;

use App\Enums\PayrollStatus;
use App\Models\Payroll;
use App\Models\Worker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an approved payroll locks: a worker's days in its period. Their
 * attendance, a wage reaching back into them, and the deductions and
 * bonuses dated in them no longer change, or the payroll would no longer
 * say what was worked out. Cancelling the payroll opens them again.
 *
 * Whoever writes one of these takes the worker's row first, as approving
 * does, so the two wait for each other.
 */
class PayrollLocks
{
    /**
     * The workers' rows, locked for the rest of the transaction, in one
     * order so two writers never wait on each other in a circle.
     *
     * @param  list<int>  $workerIds
     */
    public function lockWorkers(array $workerIds): void
    {
        Worker::query()->whereKey($workerIds)->orderBy('id')->lockForUpdate()->get();
    }

    /** The payroll (approved, not cancelled) covering this worker's day, if any. */
    public function covering(int $workerId, CarbonImmutable $day): ?Payroll
    {
        $date = $day->toDateString();

        return $this->standingWith($workerId)
            ->where('period_from', '<=', $date)
            ->where('period_to', '>=', $date)
            ->first();
    }

    /**
     * Which of these workers are in a payroll covering the day.
     *
     * @param  list<int>  $workerIds
     * @return list<int>
     */
    public function lockedOn(CarbonImmutable $day, array $workerIds): array
    {
        $date = $day->toDateString();

        return Payroll::query()
            ->where('status', '!=', PayrollStatus::Cancelled)
            ->where('period_from', '<=', $date)
            ->where('period_to', '>=', $date)
            ->join('payroll_items', 'payroll_items.payroll_id', '=', 'payrolls.id')
            ->whereIn('payroll_items.worker_id', $workerIds)
            ->pluck('payroll_items.worker_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** The last day of the last payroll this worker is in; null when in none. */
    public function lastLockedDay(int $workerId): ?CarbonImmutable
    {
        $last = $this->standingWith($workerId)->max('period_to');

        return $last === null ? null : CarbonImmutable::parse((string) $last)->startOfDay();
    }

    /**
     * @return Builder<Payroll>
     */
    private function standingWith(int $workerId): Builder
    {
        return Payroll::query()
            ->where('status', '!=', PayrollStatus::Cancelled)
            ->whereHas('items', fn (Builder $items) => $items->where('worker_id', $workerId));
    }
}
