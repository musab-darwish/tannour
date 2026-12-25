<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Initiative;
use App\Models\Shift;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Recording what the bakery spends that is not a purchase of materials,
 * and keeping the categories it is filed under. Whoever manages expenses
 * does it.
 *
 * Cash from a shift's drawer is spent today, from an open shift that holds
 * it, and comes out of that shift's expected cash (ShiftService::summary).
 * Cash from outside the drawer or a transfer may be recorded for an
 * earlier day (a bill paid last week); never for a day not come yet.
 *
 * An expense may be paid from an initiative's money, never more than is
 * left of it. A wrong expense is cancelled with its reason; one paid from
 * a drawer only while that shift is open, since a closed shift's count is
 * final.
 *
 * The request token works as in a sale: the same request twice records once.
 */
class ExpenseService
{
    public function __construct(
        private readonly ShiftService $shifts,
        private readonly InitiativeBalanceService $balances,
    ) {}

    public function saveCategory(User $by, ?ExpenseCategory $category, string $name): ExpenseCategory
    {
        Gate::forUser($by)->authorize(Permission::ManageExpenses->value);

        if ($category?->is_payroll) {
            throw ValidationException::withMessages(['name' => 'تصنيف الرواتب يخص المسير، ولا يُعدَّل.']);
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        Validator::make(['name' => $name], [
            'name' => ['required', 'string', 'min:2', 'max:50', Rule::unique('expense_categories', 'name')->ignore($category)],
        ], attributes: ['name' => 'اسم التصنيف'])->validate();

        $category ??= new ExpenseCategory;
        $category->fill(['name' => $name]);

        try {
            $category->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => 'اسم التصنيف'])]);
        }

        return $category;
    }

    /** A stopped category leaves the form; its expenses stay as they are. */
    public function setCategoryActive(User $by, ExpenseCategory $category, bool $active): ExpenseCategory
    {
        Gate::forUser($by)->authorize(Permission::ManageExpenses->value);

        if ($category->is_payroll) {
            throw ValidationException::withMessages(['name' => 'تصنيف الرواتب يخص المسير، ولا يُوقف.']);
        }

        $category->update(['is_active' => $active]);

        return $category;
    }

    /**
     * @param  array<string, string>  $input  as typed: category_id, amount, spent_on, method, shift_id, reference, initiative_id, note
     */
    public function record(User $by, array $input, string $requestToken): Expense
    {
        Gate::forUser($by)->authorize(Permission::ManageExpenses->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = Expense::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $done->recorded_by === $by->id ? $done : throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $attributes = $this->validated($input);

        try {
            return DB::transaction(function () use ($by, $attributes, $input, $requestToken): Expense {
                $method = SupplierPaymentMethod::from($attributes['method']);

                // The initiative first, as every spending from its balances does.
                if ($attributes['initiative_id'] !== null) {
                    $initiative = Initiative::query()->lockForUpdate()->findOrFail($attributes['initiative_id']);
                    $left = $this->balances->moneyOf($initiative);

                    if (bccomp($attributes['amount'], $left, 2) > 0) {
                        throw ValidationException::withMessages(['initiative_id' => 'بقي من مال '.$initiative->name.' '.Money::display($left).' فقط.']);
                    }

                    $this->ensureMoneyHadArrived($initiative, $attributes['amount'], CarbonImmutable::parse($attributes['spent_on']));
                }

                $shift = null;

                if ($method === SupplierPaymentMethod::DrawerCash) {
                    $chosen = ctype_digit($input['shift_id'] ?? '') ? Shift::query()->find((int) $input['shift_id']) : null;
                    $shift = $this->shifts->drawerFor($chosen, $attributes['amount']);
                }

                $expense = Expense::create([...$attributes, 'shift_id' => $shift?->id, 'recorded_by' => $by->id, 'request_token' => $requestToken]);

                ActivityLog::record(ActivityDescription::ExpenseRecorded, $expense, [
                    'attributes' => [
                        'category' => $expense->category->name,
                        'amount' => $expense->amount,
                        'spent_on' => $expense->spent_on->toDateString(),
                        'supplier_method' => $expense->methodLabel(),
                        'initiative' => $expense->initiative?->name,
                        'note' => $expense->note,
                    ],
                ], causer: $by);

                return $expense;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = Expense::query()->where('request_token', $requestToken)->first();

            return $done !== null && $done->recorded_by === $by->id ? $done : throw $exception;
        }
    }

    /**
     * A wrong expense, cancelled with its reason: it counts nowhere any more.
     * Cash from a drawer goes back into it, so only while that shift is open.
     */
    public function cancel(User $by, Expense $expense, string $reason): Expense
    {
        Gate::forUser($by)->authorize(Permission::ManageExpenses->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $expense, $reason): Expense {
            // The shift first, as payments out of a drawer lock it: its closing waits.
            $shift = $expense->shift_id !== null ? Shift::query()->lockForUpdate()->find($expense->shift_id) : null;
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);

            if ($expense->isCancelled()) {
                throw ValidationException::withMessages(['reason' => 'أُلغي هذا المصروف من قبل.']);
            }

            if ($expense->payroll_id !== null) {
                throw ValidationException::withMessages(['reason' => 'هذا صرف مسير رواتب: يُلغى من صفحة المسير.']);
            }

            if ($shift !== null && ! $shift->isOpen()) {
                throw ValidationException::withMessages(['reason' => 'صُرف من درج وردية أُغلقت، وعدّها نهائي، فلا يُلغى.']);
            }

            $expense->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);

            ActivityLog::record(ActivityDescription::ExpenseCancelled, $expense, [
                'attributes' => ['amount' => $expense->amount, 'spent_on' => $expense->spent_on->toDateString(), 'note' => $reason],
            ], causer: $by);

            return $expense;
        });
    }

    /**
     * Money is spent after it arrives: an expense dated before enough of the
     * initiative's money came in is refused, or a period report would start
     * below zero.
     */
    private function ensureMoneyHadArrived(Initiative $initiative, string $amount, CarbonImmutable $day): void
    {
        $room = $this->balances->moneyFrom($initiative, $day);

        if (bccomp($amount, $room, 2) <= 0) {
            return;
        }

        $date = $day->translatedFormat('j F');

        throw ValidationException::withMessages(['initiative_id' => bccomp($room, '0', 2) <= 0
            ? "لم يكن من مال {$initiative->name} شيء متاح يوم {$date}: لا يُصرف مال قبل وصوله. سجّل المصروف بتاريخ وصول المال أو بعده."
            : "مال {$initiative->name} يتسع لمصروف بتاريخ {$date} حتى ".Money::display($room).' فقط: لا يُصرف مال قبل وصوله، وما بعده محسوب لمصاريف لاحقة.',
        ]);
    }

    /**
     * @param  array<string, string>  $input
     * @return array{expense_category_id: string, amount: string, spent_on: string, method: string, reference: ?string, initiative_id: ?string, note: ?string}
     */
    private function validated(array $input): array
    {
        $method = SupplierPaymentMethod::tryFrom($input['method'] ?? '');
        $today = WorkDay::today()->toDateString();
        $note = trim($input['note'] ?? '');

        $attributes = [
            'expense_category_id' => $input['category_id'] ?? '',
            'amount' => Numbers::normalizeDigits(trim($input['amount'] ?? '')),
            // Cash from a drawer leaves it now, whatever day was typed.
            'spent_on' => $method === SupplierPaymentMethod::DrawerCash ? $today : Numbers::normalizeDigits(trim($input['spent_on'] ?? '')),
            'method' => $input['method'] ?? '',
            'reference' => $method === SupplierPaymentMethod::Transfer ? PaymentService::normalizeReference($input['reference'] ?? '') : null,
            'initiative_id' => ($input['initiative_id'] ?? '') === '' ? null : $input['initiative_id'],
            'note' => $note === '' ? null : $note,
        ];

        Validator::make($attributes, [
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('is_active', true)->where('is_payroll', false)],
            'amount' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'gt:0'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'method' => ['required', Rule::enum(SupplierPaymentMethod::class)],
            'reference' => [$method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
            'initiative_id' => ['nullable', 'integer', Rule::exists('initiatives', 'id')],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'expense_category_id.*' => 'اختر التصنيف.',
            'amount.*' => 'المبلغ أكبر من صفر، بخانتين عشريتين على الأكثر.',
            'spent_on.before_or_equal' => 'لا يُسجَّل مصروف ليوم لم يأتِ بعد.',
            'method.*' => 'اختر من أين صُرف.',
            'reference.*' => 'اكتب رقم الحوالة (حتى 60 حرفاً).',
            'initiative_id.*' => 'اختر مبادرة من القائمة، أو اتركها فارغة.',
        ], [
            'spent_on' => 'التاريخ',
            'note' => 'الملاحظة',
        ])->validate();

        $attributes['amount'] = bcadd($attributes['amount'], '0', 2);

        return $attributes;
    }
}
