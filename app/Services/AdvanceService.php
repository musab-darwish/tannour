<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\Payroll;
use App\Models\PayrollAdvanceDeduction;
use App\Models\Shift;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Advances: money a worker takes ahead of his pay, and pays back from it
 * over a number of installments. Whoever manages payroll records them.
 *
 * The money leaves as an expense's does. Cash from a shift's drawer is
 * given today, from an open shift that holds it, and comes out of that
 * shift's expected cash (ShiftService::summary). Cash from outside the
 * drawer or a transfer may be recorded for an earlier day, never before
 * the worker started nor for a day not come yet.
 *
 * A wrong advance is cancelled with its reason; one from a drawer only
 * while that shift is open, since a closed shift's count is final, and
 * none that an approved payroll took from (cancel the payroll first).
 *
 * The request token works as in a sale: the same request twice records once.
 */
class AdvanceService
{
    public const int MAX_INSTALLMENTS = 24;

    public function __construct(private readonly ShiftService $shifts) {}

    /**
     * What the worker still owes from his advances: the standing advances
     * less what payrolls (approved, not cancelled) took back from them.
     */
    public function outstandingOf(Worker $worker): string
    {
        $given = (string) $worker->advances()->standing()->sum('amount');

        $taken = (string) PayrollAdvanceDeduction::query()
            ->whereHas('advance', fn (Builder $advance) => $advance->where('worker_id', $worker->id)->whereNull('cancelled_at'))
            ->whereHas('item.payroll', fn (Builder $payroll) => $payroll->where('status', '!=', PayrollStatus::Cancelled))
            ->sum('amount');

        return bcsub($given, $taken, 2);
    }

    /**
     * What the worker owed once this payroll took its installments, as it
     * stood at the end of its period: the advances given by then, less what
     * that payroll and the ones before it took back. An advance given after
     * does not change it, so a payslip printed again reads the same.
     */
    public function outstandingAfter(Worker $worker, Payroll $payroll): string
    {
        $end = $payroll->period_to->toDateString();

        $given = (string) $worker->advances()->standing()->where('given_on', '<=', $end)->sum('amount');

        $taken = (string) PayrollAdvanceDeduction::query()
            ->whereHas('advance', fn (Builder $advance) => $advance->where('worker_id', $worker->id)->whereNull('cancelled_at')->where('given_on', '<=', $end))
            ->whereHas('item.payroll', fn (Builder $other) => $other->where('status', '!=', PayrollStatus::Cancelled)->where('period_to', '<=', $end))
            ->sum('amount');

        return bcsub($given, $taken, 2);
    }

    /**
     * @param  array<string, string>  $input  as typed: amount, installments, given_on, method, shift_id, reference, note
     */
    public function give(User $by, Worker $worker, array $input, string $requestToken): WorkerAdvance
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = WorkerAdvance::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->recorded_by === $by->id && $done->worker_id === $worker->id
                ? $done
                : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        if (! $worker->is_active) {
            throw ValidationException::withMessages(['amount' => $worker->name.' موقوف عن العمل، فلا يأخذ سلفة.']);
        }

        $attributes = $this->validated($worker, $input);

        try {
            return DB::transaction(function () use ($by, $worker, $attributes, $input, $requestToken): WorkerAdvance {
                $shift = null;

                if ($attributes['method'] === SupplierPaymentMethod::DrawerCash->value) {
                    $chosen = ctype_digit($input['shift_id'] ?? '') ? Shift::query()->find((int) $input['shift_id']) : null;
                    $shift = $this->shifts->drawerFor($chosen, $attributes['amount']);
                }

                $advance = $worker->advances()->create([
                    ...$attributes,
                    'shift_id' => $shift?->id,
                    'recorded_by' => $by->id,
                    'request_token' => $requestToken,
                ]);

                ActivityLog::record(ActivityDescription::AdvanceGiven, $advance, [
                    'attributes' => [
                        'amount' => $advance->amount,
                        'installments' => $advance->installments,
                        'given_on' => $advance->given_on->toDateString(),
                        'supplier_method' => $advance->methodLabel(),
                        'note' => $advance->note,
                    ],
                ], causer: $by);

                return $advance;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = WorkerAdvance::query()->where('request_token', $requestToken)->first();

            return $done !== null && $done->recorded_by === $by->id ? $done : throw $exception;
        }
    }

    /**
     * A wrong advance, cancelled with its reason: the worker no longer owes
     * it. Cash from a drawer goes back into it, so only while that shift is
     * open.
     */
    public function cancel(User $by, WorkerAdvance $advance, string $reason): WorkerAdvance
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $advance, $reason): WorkerAdvance {
            // The shift first, as payments out of a drawer lock it: its closing waits.
            $shift = $advance->shift_id !== null ? Shift::query()->lockForUpdate()->find($advance->shift_id) : null;
            // Then the worker, as approving a payroll does: an approval taking from it waits.
            Worker::query()->lockForUpdate()->find($advance->worker_id);
            $advance = WorkerAdvance::query()->lockForUpdate()->findOrFail($advance->id);

            if ($advance->isCancelled()) {
                throw ValidationException::withMessages(['reason' => 'أُلغيت هذه السلفة من قبل.']);
            }

            if ($shift !== null && ! $shift->isOpen()) {
                throw ValidationException::withMessages(['reason' => 'صُرفت من درج وردية أُغلقت، وعدّها نهائي، فلا تُلغى.']);
            }

            if ($advance->inPayroll()) {
                throw ValidationException::withMessages(['reason' => 'دخلت مسيراً معتمداً، فلا تُلغى إلا بإلغاء المسير.']);
            }

            $advance->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);

            ActivityLog::record(ActivityDescription::AdvanceCancelled, $advance, [
                'attributes' => ['amount' => $advance->amount, 'given_on' => $advance->given_on->toDateString(), 'note' => $reason],
            ], causer: $by);

            return $advance;
        });
    }

    /**
     * @param  array<string, string>  $input
     * @return array{amount: string, installments: int, given_on: string, method: string, reference: ?string, note: ?string}
     */
    private function validated(Worker $worker, array $input): array
    {
        $method = SupplierPaymentMethod::tryFrom($input['method'] ?? '');
        $today = WorkDay::today()->toDateString();
        $note = trim($input['note'] ?? '');

        $attributes = [
            'amount' => Numbers::normalizeDigits(trim($input['amount'] ?? '')),
            'installments' => Numbers::normalizeDigits(trim($input['installments'] ?? '')),
            // Cash from a drawer leaves it now, whatever day was typed.
            'given_on' => $method === SupplierPaymentMethod::DrawerCash ? $today : Numbers::normalizeDigits(trim($input['given_on'] ?? '')),
            'method' => $input['method'] ?? '',
            'reference' => $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($input['reference'] ?? '') : null,
            'note' => $note === '' ? null : $note,
        ];

        Validator::make($attributes, [
            'amount' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'gt:0'],
            'installments' => ['required', 'integer', 'between:1,'.self::MAX_INSTALLMENTS],
            'given_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:'.$worker->started_on->toDateString()],
            'method' => ['required', Rule::enum(SupplierPaymentMethod::class)],
            'reference' => [$method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'amount.*' => 'المبلغ أكبر من صفر، بخانتين عشريتين على الأكثر.',
            'installments.*' => 'عدد الأقساط من 1 حتى '.self::MAX_INSTALLMENTS.'.',
            'given_on.before_or_equal' => 'لا تُسجَّل سلفة ليوم لم يأتِ بعد.',
            'given_on.after_or_equal' => 'بدأ '.$worker->name.' العمل في '.$worker->started_on->translatedFormat('j F Y').'.',
            'method.*' => 'اختر من أين صُرفت.',
            'reference.*' => 'اكتب رقم الحوالة (حتى 60 حرفاً).',
        ], [
            'given_on' => 'التاريخ',
            'note' => 'الملاحظة',
        ])->validate();

        $amount = bcadd($attributes['amount'], '0', 2);
        $installments = (int) $attributes['installments'];

        // A cent at least in each pay: 0.05 over 10 installments is not a plan.
        if (bccomp(bcdiv($amount, (string) $installments, 2), '0.01', 2) < 0) {
            throw ValidationException::withMessages(['installments' => 'الأقساط أكثر من المبلغ. قلّل عددها.']);
        }

        return [...$attributes, 'amount' => $amount, 'installments' => $installments];
    }
}
