<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\DefaultRole;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Expenses\Categories;
use App\Livewire\Expenses\Index;
use App\Models\Activity;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Models\User;
use App\Services\ExpenseService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private ExpenseService $expenses;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-06 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->expenses = app(ExpenseService::class);
        $this->shift = Shift::factory()->create();   // 200 in the drawer
    }

    private function category(string $name): ExpenseCategory
    {
        return ExpenseCategory::query()->where('name', $name)->sole();
    }

    /**
     * @param  array<string, string>  $input
     */
    private function spend(array $input = [], ?string $token = null, ?User $by = null): Expense
    {
        return $this->expenses->record($by ?? $this->accountant, [
            'category_id' => (string) $this->category('كهرباء')->id,
            'amount' => '150',
            'spent_on' => '2026-12-01',
            'method' => 'other_cash',
            'shift_id' => '',
            'reference' => '',
            'note' => '',
            ...$input,
        ], $token ?? (string) Str::uuid());
    }

    public function test_the_common_categories_come_with_the_system(): void
    {
        $this->assertSame(['إيجار', 'كهرباء', 'ماء', 'غاز ووقود', 'صيانة', 'رواتب', 'أخرى'], ExpenseCategory::query()->orderBy('id')->pluck('name')->all());
        $this->assertSame(['رواتب'], ExpenseCategory::query()->where('is_payroll', true)->pluck('name')->all());
    }

    public function test_an_expense_from_outside_the_drawer_keeps_its_day(): void
    {
        $expense = $this->spend(['amount' => '١٥٠٫٥', 'note' => '  فاتورة نوفمبر ']);

        $this->assertSame(['150.50', '2026-12-01', SupplierPaymentMethod::OtherCash, null, 'فاتورة نوفمبر'], [$expense->amount, $expense->spent_on->toDateString(), $expense->method, $expense->shift_id, $expense->note]);
        $this->assertSame('200.00', app(ShiftService::class)->expectedCash($this->shift));
    }

    public function test_cash_from_a_drawer_is_spent_today_and_lowers_the_count(): void
    {
        $expense = $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '45', 'spent_on' => '2026-11-20']);

        $this->assertSame(['2026-12-06', $this->shift->id], [$expense->spent_on->toDateString(), $expense->shift_id]);

        $summary = app(ShiftService::class)->summary($this->shift);
        $this->assertSame(['45.00', '155.00'], [$summary['expenses'], $summary['expected']]);

        try {
            $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '155.01']);
            $this->fail('Spent more than the drawer holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('155.00', $exception->errors()['shift'][0]);
        }

        app(ShiftService::class)->close($this->shift, $this->shift->user->assignRole(DefaultRole::Cashier), '155', '155');

        $this->expectException(ValidationException::class);
        $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '1']);
    }

    public function test_a_transfer_needs_its_number(): void
    {
        try {
            $this->spend(['method' => 'transfer']);
            $this->fail('A transfer was recorded without its number.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }

        $this->assertSame('تحويل 778', $this->spend(['method' => 'transfer', 'reference' => '٧٧٨'])->methodLabel());
    }

    public function test_wrong_input_is_refused(): void
    {
        $cases = [
            'expense_category_id' => ['category_id' => (string) $this->category('رواتب')->id],
            'amount' => ['amount' => '0'],
            'spent_on' => ['spent_on' => '2026-12-07'],
            'method' => ['method' => 'cheque'],
            'note' => ['note' => str_repeat('م', 201)],
        ];

        $stopped = $this->category('ماء');
        $stopped->update(['is_active' => false]);
        $cases['expense_category_id '] = ['category_id' => (string) $stopped->id];

        foreach ($cases as $field => $input) {
            try {
                $this->spend($input);
                $this->fail("Accepted a wrong {$field}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(trim($field), $exception->errors());
            }
        }

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_the_same_request_records_once_and_nothing_changes_it(): void
    {
        $token = (string) Str::uuid();
        $first = $this->spend(token: $token);

        $this->assertTrue($first->is($this->spend(token: $token)));
        $this->assertSame(1, Expense::query()->count());

        foreach ([fn () => $first->update(['amount' => '1']), fn () => $first->delete()] as $change) {
            try {
                $change();
                $this->fail('The model changed an expense.');
            } catch (LogicException) {
            }
        }

        foreach ([fn () => DB::table('expenses')->update(['amount' => '1']), fn () => DB::table('expenses')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to an expense.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('expenses: an expense cannot', $exception->getMessage());
            }
        }
    }

    public function test_categories_are_added_renamed_and_stopped_but_not_the_payroll_one(): void
    {
        $cleaning = $this->expenses->saveCategory($this->accountant, null, '  نظافة  ');
        $this->expenses->saveCategory($this->accountant, $cleaning, 'نظافة وتعقيم');
        $this->expenses->setCategoryActive($this->accountant, $cleaning, false);

        $this->assertSame(['نظافة وتعقيم', false], [$cleaning->fresh()?->name, $cleaning->fresh()?->is_active]);
        $this->assertSame(ActivityLogName::Expenses->value, Activity::where('description', ActivityDescription::ExpenseCategoryCreated->value)->sole()->log_name);

        $payroll = $this->category('رواتب');

        foreach ([
            fn () => $this->expenses->saveCategory($this->accountant, $payroll, 'أجور'),
            fn () => $this->expenses->setCategoryActive($this->accountant, $payroll, false),
            fn () => $this->expenses->saveCategory($this->accountant, null, 'كهرباء'),
        ] as $refused) {
            try {
                $refused();
                $this->fail('A refused category change went through.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame(['رواتب', true], [$payroll->fresh()?->name, $payroll->fresh()?->is_active]);
    }

    public function test_only_who_manages_expenses_records_them(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        foreach ([
            fn () => $this->spend(by: $cashier),
            fn () => $this->expenses->saveCategory($cashier, null, 'نظافة'),
            fn () => $this->expenses->setCategoryActive($cashier, $this->category('ماء'), false),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A cashier changed expenses.');
            } catch (AuthorizationException) {
            }
        }

        $this->actingAs($cashier)->get(route('expenses.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('expenses.categories'))->assertForbidden();
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_the_log_tells_what_was_spent_and_from_where(): void
    {
        $this->shift->user->update(['name' => 'سامي']);
        $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '30', 'note' => 'سبّاك']);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::ExpenseRecorded->value)->sole());
        $rows = collect($entry->changes())->keyBy('label');

        $this->assertSame('مصروف كهرباء', $entry->subjectName());
        $this->assertSame(['كهرباء', '30.00 ₪', '6 ديسمبر 2026', 'نقداً من درج وردية سامي', 'سبّاك'], [
            $rows['التصنيف']['new'], $rows['المبلغ']['new'], $rows['التاريخ']['new'], $rows['طريقة الدفع']['new'], $rows['السبب']['new'] ?? $rows['ملاحظة']['new'] ?? null,
        ]);
    }

    public function test_the_screen_records_and_totals_the_month(): void
    {
        $this->spend(['amount' => '100', 'spent_on' => '2026-11-15']);

        Livewire::actingAs($this->accountant)->test(Index::class)
            ->assertSet('method', 'other_cash')
            ->set('categoryId', (string) $this->category('صيانة')->id)
            ->set('amount', '')
            ->call('save')
            ->assertHasErrors('amount')
            ->set('amount', '60')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('amount', '')
            ->assertSee(['مصاريف ديسمبر 2026', '60.00'])
            ->set('month', '2026-11')
            ->assertSee(['مصاريف نوفمبر 2026', '100.00'])
            ->assertDontSee('صيانة</span>', false);

        $this->assertSame(['60.00', '2026-12-06'], [Expense::query()->latest('id')->firstOrFail()->amount, Expense::query()->latest('id')->firstOrFail()->spent_on->toDateString()]);

        Livewire::actingAs($this->accountant)->test(Categories::class)
            ->set('name', 'نظافة')
            ->call('save')
            ->assertSee('نظافة')
            ->call('setActive', $this->category('رواتب')->id, false)
            ->assertSee('من المسير');

        $this->assertTrue($this->category('رواتب')->is_active);
    }
}
