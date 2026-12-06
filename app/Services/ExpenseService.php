<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Models\User;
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
 * Recording what the bakery spends that is not a purchase of materials,
 * and keeping the categories it is filed under. Whoever manages expenses
 * does it.
 *
 * Cash from a shift's drawer is spent today, from an open shift that holds
 * it, and comes out of that shift's expected cash (ShiftService::summary).
 * Cash from outside the drawer or a transfer may be recorded for an
 * earlier day (a bill paid last week); never for a day not come yet.
 *
 * The request token works as in a sale: the same request twice records once.
 */
class ExpenseService
{
    public function __construct(private readonly ShiftService $shifts) {}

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
     * @param  array<string, string>  $input  as typed: category_id, amount, spent_on, method, shift_id, reference, note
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
     * @param  array<string, string>  $input
     * @return array{expense_category_id: string, amount: string, spent_on: string, method: string, reference: ?string, note: ?string}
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
            'note' => $note === '' ? null : $note,
        ];

        Validator::make($attributes, [
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('is_active', true)->where('is_payroll', false)],
            'amount' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'gt:0'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'method' => ['required', Rule::enum(SupplierPaymentMethod::class)],
            'reference' => [$method === SupplierPaymentMethod::Transfer ? 'required' : 'nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'expense_category_id.*' => 'اختر التصنيف.',
            'amount.*' => 'المبلغ أكبر من صفر، بخانتين عشريتين على الأكثر.',
            'spent_on.before_or_equal' => 'لا يُسجَّل مصروف ليوم لم يأتِ بعد.',
            'method.*' => 'اختر من أين صُرف.',
            'reference.*' => 'اكتب رقم الحوالة (حتى 60 حرفاً).',
        ], [
            'spent_on' => 'التاريخ',
            'note' => 'الملاحظة',
        ])->validate();

        $attributes['amount'] = bcadd($attributes['amount'], '0', 2);

        return $attributes;
    }
}
