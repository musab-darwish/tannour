<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\Shift;
use App\Models\User;
use App\Models\Worker;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\PayrollLine;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
 *
 * Paying it is the whole payroll at once, by whoever manages payrolls: one
 * expense in the payroll category, from a drawer, other cash or a
 * transfer. A payroll of nothing is marked paid with no expense. A wrong
 * payment is undone with its reason by whoever approves payrolls (its
 * expense cancelled; from a drawer only while that shift is open), and the
 * payroll is approved again. A paid payroll is not cancelled.
 */
class PayrollService
{
    public function __construct(
        private readonly PayrollCalculator $calculator,
        private readonly ShiftService $shifts,
    ) {}

    /**
     * A period that ends today is over once today's attendance is in: a
     * daily wage is paid at the end of its day. Before that, approving it
     * would leave today unpaid on a daily or hourly wage and lock its
     * attendance, so it waits. The names of the active workers with no
     * attendance today, when the period ends today (a stopped worker is
     * not on the sheet, and is owed nothing for a day not worked).
     *
     * @param  list<PayrollLine>  $lines
     * @return list<string>
     */
    public function todayUnrecorded(array $lines, CarbonInterface $to): array
    {
        $today = WorkDay::today();

        if (! $to->isSameDay($today)) {
            return [];
        }

        return array_values(array_map(
            fn (PayrollLine $line): string => $line->worker->name,
            array_filter($lines, fn (PayrollLine $line): bool => $line->worker->is_active
                && array_filter($line->unrecorded, fn (CarbonInterface $day): bool => $day->isSameDay($today)) !== []),
        ));
    }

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

                $unrecorded = $this->todayUnrecorded($lines, $toDay);

                if ($unrecorded !== []) {
                    throw ValidationException::withMessages(['period' => 'اليوم آخر يوم في الفترة، ولم يُسجَّل حضوره بعد عند: '.implode('، ', $unrecorded).'. سجّله أولاً، أو اعتمد المسير غداً.']);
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

            if ($payroll->isPaid()) {
                throw ValidationException::withMessages(['reason' => 'صُرف هذا المسير: يُلغى صرفه أولاً.']);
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
     * @param  array<string, string>  $input  as typed: method, shift_id, reference, paid_on
     */
    public function pay(User $by, Payroll $payroll, array $input, string $requestToken): Payroll
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        // The same request twice: what the first one did.
        $done = Expense::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->recorded_by === $by->id && $done->payroll_id === $payroll->id
                ? $payroll->fresh() ?? $payroll
                : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $nothing = bccomp($payroll->total_net, '0', 2) === 0;
        $payment = $nothing ? null : $this->validatedPayment($payroll, $input);

        try {
            return DB::transaction(function () use ($by, $payroll, $input, $payment, $requestToken): Payroll {
                // The drawer first, as every payment out of one locks it: its closing waits.
                $shift = null;

                if ($payment !== null && $payment['method'] === SupplierPaymentMethod::DrawerCash) {
                    $chosen = ctype_digit($input['shift_id'] ?? '') ? Shift::query()->find((int) $input['shift_id']) : null;
                    $shift = $this->shifts->drawerFor($chosen, $payroll->total_net);
                }

                $payroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);

                if ($payroll->status !== PayrollStatus::Approved) {
                    throw ValidationException::withMessages(['payment' => $payroll->isPaid() ? 'صُرف هذا المسير من قبل.' : 'أُلغي هذا المسير، فلا يُصرف.']);
                }

                $expense = null;

                if ($payment !== null) {
                    $expense = Expense::create([
                        'expense_category_id' => ExpenseCategory::query()->where('is_payroll', true)->value('id'),
                        'amount' => $payroll->total_net,
                        'spent_on' => $payment['paid_on'],
                        'method' => $payment['method'],
                        'shift_id' => $shift?->id,
                        'reference' => $payment['reference'],
                        'note' => 'مسير '.$payroll->label(),
                        'payroll_id' => $payroll->id,
                        'recorded_by' => $by->id,
                        'request_token' => $requestToken,
                    ]);
                }

                $payroll->update(['status' => PayrollStatus::Paid, 'paid_at' => now(), 'paid_by' => $by->id]);

                ActivityLog::record(ActivityDescription::PayrollPaid, $payroll, [
                    'attributes' => [
                        'amount' => $payroll->total_net,
                        'spent_on' => $expense?->spent_on->toDateString(),
                        'supplier_method' => $expense?->methodLabel(),
                        'reference' => $expense?->reference,
                    ],
                ], causer: $by);

                return $payroll;
            });
        } catch (UniqueConstraintViolationException) {
            // Another payment of it, at the same moment, went first.
            throw ValidationException::withMessages(['payment' => 'صُرف هذا المسير من قبل.']);
        }
    }

    public function cancelPayment(User $by, Payroll $payroll, string $reason): Payroll
    {
        Gate::forUser($by)->authorize(Permission::ApprovePayroll->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب إلغاء الصرف (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $payroll, $reason): Payroll {
            $standing = fn () => Expense::query()->where('payroll_id', $payroll->id)->whereNull('cancelled_at');

            // The drawer first, as every payment out of one locks it.
            $shiftId = $standing()->value('shift_id');
            $shift = $shiftId !== null ? Shift::query()->lockForUpdate()->find($shiftId) : null;
            $payroll = Payroll::query()->lockForUpdate()->findOrFail($payroll->id);
            $expense = $standing()->lockForUpdate()->first();

            if (! $payroll->isPaid()) {
                throw ValidationException::withMessages(['reason' => 'هذا المسير غير مصروف.']);
            }

            if ($shift !== null && ! $shift->isOpen()) {
                throw ValidationException::withMessages(['reason' => 'صُرف من درج وردية أُغلقت، وعدّها نهائي، فلا يُلغى صرفه.']);
            }

            $expense?->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);
            $payroll->update(['status' => PayrollStatus::Approved, 'paid_at' => null, 'paid_by' => null]);

            ActivityLog::record(ActivityDescription::PayrollPaymentCancelled, $payroll, [
                'attributes' => ['amount' => $expense->amount ?? '0.00', 'supplier_method' => $expense?->methodLabel(), 'note' => $reason],
            ], causer: $by);

            return $payroll;
        });
    }

    /**
     * How it is paid: from a drawer today, otherwise on a day from its
     * approval until today.
     *
     * @param  array<string, string>  $input
     * @return array{method: SupplierPaymentMethod, paid_on: string, reference: ?string}
     */
    private function validatedPayment(Payroll $payroll, array $input): array
    {
        $method = SupplierPaymentMethod::tryFrom($input['method'] ?? '');
        $today = WorkDay::today()->toDateString();
        $approvedOn = $payroll->approved_at->timezone(config('app.timezone'))->toDateString();

        $attributes = [
            'method' => $input['method'] ?? '',
            'paid_on' => $method === SupplierPaymentMethod::DrawerCash ? $today : Numbers::normalizeDigits(trim($input['paid_on'] ?? '')),
            'reference' => $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($input['reference'] ?? '') : null,
        ];

        Validator::make($attributes, [
            'method' => ['required', Rule::enum(SupplierPaymentMethod::class)],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$approvedOn, 'before_or_equal:'.$today],
            'reference' => [$method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
        ], [
            'method.*' => 'اختر من أين يُصرف.',
            'paid_on.after_or_equal' => 'يُصرف بعد اعتماده: من '.CarbonImmutable::parse($approvedOn)->translatedFormat('j F Y').'.',
            'paid_on.before_or_equal' => 'لا يُسجَّل صرف ليوم لم يأتِ بعد.',
            'reference.*' => 'اكتب رقم الحوالة (حتى 60 حرفاً).',
        ], ['paid_on' => 'تاريخ الصرف'])->validate();

        return ['method' => $method ?? SupplierPaymentMethod::OtherCash, 'paid_on' => $attributes['paid_on'], 'reference' => $attributes['reference']];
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
