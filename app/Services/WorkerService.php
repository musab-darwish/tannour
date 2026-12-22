<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\PayFrequency;
use App\Enums\Permission;
use App\Enums\WageType;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerWage;
use App\Support\ActivityLog;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the bakery's workers and their wages: add, edit, stop and bring
 * back, never delete (attendance and payrolls point to them). Whoever
 * manages payroll does it.
 *
 * A wage is never changed: a raise, or a mistake fixed, is a new wage from
 * a day on, so a payroll already worked out reads the same wage again.
 * Two wages from the same day: the one entered last counts.
 *
 * Once a worker is in an approved payroll, a new wage starts after its
 * last day, and the day he started no longer moves: either would change
 * what the payroll worked out.
 */
class WorkerService
{
    public function __construct(private readonly PayrollLocks $locks) {}

    private const array ATTRIBUTES = [
        'name' => 'اسم العامل',
        'phone' => 'الجوال',
        'job' => 'الوظيفة',
        'started_on' => 'تاريخ البدء',
        'pay_frequency' => 'دورية الصرف',
        'wage_type' => 'نوع الأجر',
        'wage' => 'الأجر',
        'wage_from' => 'تاريخ بدء الأجر',
    ];

    /**
     * A new worker and the wage they start on, together.
     *
     * @param  array<string, string>  $input  as typed: name, phone, job, started_on, pay_frequency, wage_type, wage
     */
    public function create(User $by, array $input): Worker
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $attributes = $this->validated($input);
        $wage = $this->validatedWage($input['wage_type'] ?? '', $input['wage'] ?? '', $attributes['started_on']);

        return $this->guardingDuplicates(fn (): Worker => DB::transaction(function () use ($by, $attributes, $wage): Worker {
            $worker = Worker::create($attributes);
            $this->addWage($by, $worker, $wage);

            return $worker;
        }));
    }

    /**
     * The wage is not edited here: it changes through setWage.
     *
     * @param  array<string, string>  $input  as typed: name, phone, job, started_on, pay_frequency
     */
    public function update(User $by, Worker $worker, array $input): Worker
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $attributes = $this->validated($input, $worker);

        // Days before the first wage would have no wage to pay them by.
        $firstWage = $worker->wages()->min('starts_on');

        if ($firstWage !== null && $attributes['started_on'] < CarbonImmutable::parse($firstWage)->toDateString()) {
            throw ValidationException::withMessages([
                'started_on' => 'أول أجر له يبدأ في '.CarbonImmutable::parse($firstWage)->translatedFormat('j F Y').'. حدّد أجراً من تاريخ البدء الجديد أولاً.',
            ]);
        }

        return $this->guardingDuplicates(fn (): Worker => DB::transaction(function () use ($worker, $attributes): Worker {
            $this->locks->lockWorkers([$worker->id]);

            if ($attributes['started_on'] !== $worker->started_on->toDateString() && $this->locks->lastLockedDay($worker->id) !== null) {
                throw ValidationException::withMessages(['started_on' => 'له مسير معتمد، فلا يتغير يوم بدئه.']);
            }

            $worker->update($attributes);

            return $worker;
        }));
    }

    /** A stopped worker leaves attendance and new payrolls; their history stays. */
    public function setActive(User $by, Worker $worker, bool $active): Worker
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $worker->update(['is_active' => $active]);

        return $worker;
    }

    /**
     * A new wage from a day on: a raise, or the fix of a wrong one.
     */
    public function setWage(User $by, Worker $worker, string $type, string $amount, string $startsOn): WorkerWage
    {
        Gate::forUser($by)->authorize(Permission::ManagePayroll->value);

        $wage = $this->validatedWage($type, $amount, Numbers::normalizeDigits(trim($startsOn)));

        return DB::transaction(function () use ($by, $worker, $wage): WorkerWage {
            $this->locks->lockWorkers([$worker->id]);
            $last = $this->locks->lastLockedDay($worker->id);

            if ($last !== null && $wage['starts_on'] <= $last->toDateString()) {
                throw ValidationException::withMessages([
                    'wage_from' => 'له مسير معتمد حتى '.$last->translatedFormat('j F Y').': الأجر الجديد يبدأ بعده.',
                ]);
            }

            return $this->addWage($by, $worker, $wage);
        });
    }

    /**
     * @param  array{type: string, amount: string, starts_on: string}  $wage
     */
    private function addWage(User $by, Worker $worker, array $wage): WorkerWage
    {
        $previous = $worker->wageOn(CarbonImmutable::parse($wage['starts_on']));

        $saved = $worker->wages()->create([...$wage, 'created_by' => $by->id]);

        ActivityLog::record(ActivityDescription::WageSet, $worker, [
            'old' => $previous ? ['wage_type' => $previous->type->value, 'wage' => $previous->amount] : [],
            'attributes' => ['wage_type' => $wage['type'], 'wage' => $saved->amount, 'wage_from' => $wage['starts_on']],
        ], causer: $by);

        return $saved;
    }

    /**
     * @param  array<string, string>  $input
     * @return array{name: string, phone: ?string, job: string, started_on: string, pay_frequency: string}
     */
    private function validated(array $input, ?Worker $ignore = null): array
    {
        $phone = trim($input['phone'] ?? '');
        $digits = Numbers::phoneDigits($phone);

        $attributes = [
            'name' => self::tidy($input['name'] ?? ''),
            // Letters with no digits stay as typed, so they fail the rule instead of vanishing.
            'phone' => $phone === '' ? null : ($digits !== '' ? $digits : $phone),
            'job' => self::tidy($input['job'] ?? ''),
            'started_on' => Numbers::normalizeDigits(trim($input['started_on'] ?? '')),
            'pay_frequency' => $input['pay_frequency'] ?? '',
        ];

        Validator::make($attributes, [
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('workers', 'name')->ignore($ignore)],
            'phone' => ['nullable', 'string', 'digits_between:7,15'],
            'job' => ['required', 'string', 'min:2', 'max:50'],
            'started_on' => ['required', 'date_format:Y-m-d'],
            'pay_frequency' => ['required', Rule::enum(PayFrequency::class)],
        ], [
            'pay_frequency.*' => 'اختر متى يُصرف أجره.',
        ], self::ATTRIBUTES)->validate();

        return $attributes;
    }

    /**
     * @return array{type: string, amount: string, starts_on: string}
     */
    private function validatedWage(string $type, string $amount, string $startsOn): array
    {
        $wage = ['wage_type' => $type, 'wage' => Numbers::normalizeDigits(trim($amount)), 'wage_from' => $startsOn];

        Validator::make($wage, [
            'wage_type' => ['required', Rule::enum(WageType::class)],
            'wage' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'gt:0'],
            'wage_from' => ['required', 'date_format:Y-m-d'],
        ], [
            'wage_type.*' => 'اختر نوع الأجر.',
            'wage.*' => 'اكتب الأجر: رقم أكبر من صفر، بخانتين عشريتين على الأكثر.',
        ], self::ATTRIBUTES)->validate();

        return ['type' => $wage['wage_type'], 'amount' => $wage['wage'], 'starts_on' => $wage['wage_from']];
    }

    /** "  أبو   محمد " → "أبو محمد", so spacing cannot create a duplicate. */
    private static function tidy(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Two people adding the same name at the same moment both pass the
     * check above; the database's unique index stops the second one.
     *
     * @param  callable(): Worker  $write
     */
    private function guardingDuplicates(callable $write): Worker
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => self::ATTRIBUTES['name']])]);
        }
    }
}
