<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use App\Models\Worker;
use App\Support\ActivityLog;
use App\Support\PayrollLine;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Approving a payroll: the draft is worked out once more, under a lock on
 * the workers it covers, and frozen as it stands. Only whoever may approve
 * payrolls does it.
 *
 * It is refused for a period not over yet, when a worker's pay is below
 * zero (deductions larger than it), or when a worker is already in another
 * payroll covering one of its days. Warnings (unrecorded days, an
 * installment the pay could not take) do not stop it: they were shown.
 *
 * The request token works as in a sale: the same request twice approves once.
 *
 * An approved payroll is cancelled with its reason, by the same people:
 * its days open again for corrections, and what it took from advances is
 * owed again. It stays, marked cancelled, and a new one can be approved.
 */
class PayrollService
{
    public function __construct(private readonly PayrollCalculator $calculator) {}

    public function approve(User $by, string $frequency, string $from, string $to, string $requestToken): Payroll
    {
        Gate::forUser($by)->authorize(Permission::ApprovePayroll->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Payroll::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->approved_by === $by->id ? $done : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $payFrequency = PayFrequency::tryFrom($frequency);
        $fromDay = TypedDate::parse($from);
        $toDay = TypedDate::parse($to);

        if ($payFrequency === null || $fromDay === null || $toDay === null) {
            throw ValidationException::withMessages(['period' => 'اختر الدورية والفترة.']);
        }

        if ($toDay->isAfter(WorkDay::today())) {
            throw ValidationException::withMessages(['period' => 'الفترة لم تنتهِ بعد: يُعتمد المسير بعد آخر يوم فيها.']);
        }

        try {
            return DB::transaction(function () use ($by, $payFrequency, $fromDay, $toDay, $requestToken): Payroll {
                // Every worker it may cover, locked: no attendance, wage or deduction moves under it.
                Worker::query()->where('pay_frequency', $payFrequency)->orderBy('id')->lockForUpdate()->get();

                $lines = $this->calculator->calculate($payFrequency, $fromDay, $toDay);

                if ($lines === []) {
                    throw ValidationException::withMessages(['period' => 'لا عمال بهذه الدورية في هذه الفترة.']);
                }

                $negative = array_filter($lines, fn (PayrollLine $line): bool => $line->isNegative());

                if ($negative !== []) {
                    throw ValidationException::withMessages(['period' => 'الخصومات أكبر من الأجر عند: '.implode('، ', array_map(fn (PayrollLine $line): string => $line->worker->name, $negative)).'. عدّلها أولاً.']);
                }

                $this->ensureNoOverlap(array_map(fn (PayrollLine $line): int => $line->worker->id, $lines), $fromDay->toDateString(), $toDay->toDateString());

                $total = array_reduce($lines, fn (string $sum, PayrollLine $line): string => bcadd($sum, $line->net, 2), '0.00');

                $payroll = Payroll::create([
                    'frequency' => $payFrequency,
                    'period_from' => $fromDay->toDateString(),
                    'period_to' => $toDay->toDateString(),
                    'status' => PayrollStatus::Approved,
                    'total_net' => $total,
                    'approved_by' => $by->id,
                    'approved_at' => now(),
                    'request_token' => $requestToken,
                ]);

                foreach ($lines as $line) {
                    $this->freeze($payroll, $line);
                }

                ActivityLog::record(ActivityDescription::PayrollApproved, $payroll, [
                    'attributes' => [
                        'pay_frequency' => $payFrequency->value,
                        'period_from' => $payroll->period_from->toDateString(),
                        'period_to' => $payroll->period_to->toDateString(),
                        'workers' => count($lines),
                        'total' => $payroll->total_net,
                    ],
                ], causer: $by);

                return $payroll;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Payroll::query()->where('request_token', $requestToken)->first();

            return $done !== null && $done->approved_by === $by->id ? $done : throw $exception;
        }
    }

    public function cancel(User $by, Payroll $payroll, string $reason): Payroll
    {
        Gate::forUser($by)->authorize(Permission::ApprovePayroll->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $payroll, $reason): Payroll {
            // The workers first, as approving and every correction does.
            Worker::query()->whereKey($payroll->items()->pluck('worker_id'))->orderBy('id')->lockForUpdate()->get();
            $payroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);

            if ($payroll->status === PayrollStatus::Cancelled) {
                throw ValidationException::withMessages(['reason' => 'أُلغي هذا المسير من قبل.']);
            }

            $payroll->update([
                'status' => PayrollStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancelled_reason' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::PayrollCancelled, $payroll, [
                'attributes' => [
                    'pay_frequency' => $payroll->frequency->value,
                    'period_from' => $payroll->period_from->toDateString(),
                    'period_to' => $payroll->period_to->toDateString(),
                    'total' => $payroll->total_net,
                    'note' => $reason,
                ],
            ], causer: $by);

            return $payroll;
        });
    }

    /**
     * The payroll (approved, not cancelled) that already covers a worker on
     * one of these days, if any.
     *
     * @param  list<int>  $workerIds
     */
    private function ensureNoOverlap(array $workerIds, string $from, string $to): void
    {
        $taken = PayrollItem::query()
            ->with(['worker', 'payroll'])
            ->whereIn('worker_id', $workerIds)
            ->whereHas('payroll', fn (Builder $payroll) => $payroll
                ->where('status', '!=', PayrollStatus::Cancelled)
                ->where('period_from', '<=', $to)
                ->where('period_to', '>=', $from))
            ->get();

        if ($taken->isNotEmpty()) {
            throw ValidationException::withMessages([
                'period' => 'في مسير معتمد آخر لأيام من هذه الفترة: '.$taken->map(fn (PayrollItem $item): string => $item->worker->name.' ('.$item->payroll->label().')')->implode('، ').'.',
            ]);
        }
    }

    private function freeze(Payroll $payroll, PayrollLine $line): void
    {
        $item = $payroll->items()->create([
            'worker_id' => $line->worker->id,
            'days_present' => $line->days['present'],
            'days_half' => $line->days['half_day'],
            'days_leave' => $line->days['leave'],
            'days_absent' => $line->days['absent'],
            'days_unrecorded' => count($line->unrecorded),
            'hours' => $line->hours,
            'wage' => $line->wage,
            'bonuses' => $line->bonuses,
            'deductions' => $line->deductions,
            'advances' => $line->advancesTaken,
            'net' => $line->net,
        ]);

        $item->adjustments()->attach(array_map(fn ($adjustment): int => $adjustment->id, $line->adjustments));

        foreach ($line->advances as $installment) {
            $item->advanceDeductions()->create([
                'worker_advance_id' => $installment['advance']->id,
                'due' => $installment['due'],
                'amount' => $installment['taken'],
            ]);
        }
    }
}
