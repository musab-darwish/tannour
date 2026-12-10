<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\AdjustmentKind;
use App\Enums\Permission;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Deductions and bonuses: an amount taken off a worker's pay, or added to
 * it, with its reason. Whoever manages payroll records them. No money
 * moves now: the payroll whose period covers the day applies it.
 *
 * Absence is not one of them: a day not worked is already unpaid by the
 * attendance, and a deduction for it would take it off twice.
 *
 * A wrong one is cancelled with its reason. The request token works as in
 * a sale: the same request twice records once.
 */
class AdjustmentService
{
    /**
     * @param  array<string, string>  $input  as typed: kind, amount, applies_on, reason
     */
    public function record(User $by, Worker $worker, array $input, string $requestToken): WorkerAdjustment
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = WorkerAdjustment::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->recorded_by === $by->id && $done->worker_id === $worker->id
                ? $done
                : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        // A stopped worker is in no new payroll: it would never be applied.
        if (! $worker->is_active) {
            throw ValidationException::withMessages(['amount' => $worker->name.' موقوف عن العمل، فلا يُسجَّل له خصم ولا مكافأة.']);
        }

        $attributes = $this->validated($worker, $input);

        try {
            return DB::transaction(function () use ($by, $worker, $attributes, $requestToken): WorkerAdjustment {
                $adjustment = $worker->adjustments()->create([...$attributes, 'recorded_by' => $by->id, 'request_token' => $requestToken]);

                ActivityLog::record(ActivityDescription::AdjustmentRecorded, $adjustment, [
                    'attributes' => [
                        'adjustment_kind' => $adjustment->kind->label(),
                        'amount' => $adjustment->amount,
                        'applies_on' => $adjustment->applies_on->toDateString(),
                        'note' => $adjustment->reason,
                    ],
                ], causer: $by);

                return $adjustment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = WorkerAdjustment::query()->where('request_token', $requestToken)->first();

            return $done !== null && $done->recorded_by === $by->id ? $done : throw $exception;
        }
    }

    /** A wrong deduction or bonus, cancelled with its reason: no payroll applies it. */
    public function cancel(User $by, WorkerAdjustment $adjustment, string $reason): WorkerAdjustment
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $adjustment, $reason): WorkerAdjustment {
            $adjustment = WorkerAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);

            if ($adjustment->isCancelled()) {
                throw ValidationException::withMessages(['reason' => 'أُلغي من قبل.']);
            }

            $adjustment->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);

            ActivityLog::record(ActivityDescription::AdjustmentCancelled, $adjustment, [
                'attributes' => ['adjustment_kind' => $adjustment->kind->label(), 'amount' => $adjustment->amount, 'note' => $reason],
            ], causer: $by);

            return $adjustment;
        });
    }

    /**
     * @param  array<string, string>  $input
     * @return array{kind: string, amount: string, applies_on: string, reason: string}
     */
    private function validated(Worker $worker, array $input): array
    {
        $today = WorkDay::today()->toDateString();

        $attributes = [
            'kind' => $input['kind'] ?? '',
            'amount' => Numbers::normalizeDigits(trim($input['amount'] ?? '')),
            'applies_on' => Numbers::normalizeDigits(trim($input['applies_on'] ?? '')),
            'reason' => trim((string) preg_replace('/\s+/u', ' ', $input['reason'] ?? '')),
        ];

        Validator::make($attributes, [
            'kind' => ['required', Rule::enum(AdjustmentKind::class)],
            'amount' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'gt:0'],
            'applies_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:'.$worker->started_on->toDateString()],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ], [
            'kind.*' => 'اختر: خصم أم مكافأة.',
            'amount.*' => 'المبلغ أكبر من صفر، بخانتين عشريتين على الأكثر.',
            'applies_on.before_or_equal' => 'لا يُسجَّل ليوم لم يأتِ بعد.',
            'applies_on.after_or_equal' => 'بدأ '.$worker->name.' العمل في '.$worker->started_on->translatedFormat('j F Y').'.',
            'reason.*' => 'اكتب السبب (من 5 أحرف حتى 200).',
        ], [
            'applies_on' => 'التاريخ',
        ])->validate();

        return [...$attributes, 'amount' => bcadd($attributes['amount'], '0', 2)];
    }
}
