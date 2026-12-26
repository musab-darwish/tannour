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
use App\Models\Initiative;
use App\Models\InitiativeReceipt;
use App\Models\Shift;
use App\Models\User;
use App\Services\ExpenseService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReceiptService;
use App\Services\InitiativeReportService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use App\Support\Money;
use Carbon\CarbonImmutable;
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

    public function test_a_wrong_expense_is_cancelled_once_with_its_reason(): void
    {
        $drawer = $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '45']);
        $shifts = app(ShiftService::class);
        $this->assertSame('155.00', $shifts->expectedCash($this->shift));

        try {
            $this->expenses->cancel($this->accountant, $drawer, 'خطأ');
            $this->fail('Cancelled without a real reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->expenses->cancel($this->accountant, $drawer, 'سُجّل مرتين');

        $this->assertSame(['سُجّل مرتين', $this->accountant->id], [$drawer->fresh()?->cancelled_reason, $drawer->fresh()?->cancelled_by]);
        $this->assertSame('200.00', $shifts->expectedCash($this->shift));
        $this->assertSame(ActivityLogName::Expenses->value, Activity::where('description', ActivityDescription::ExpenseCancelled->value)->sole()->log_name);

        $this->expectException(ValidationException::class);
        $this->expenses->cancel($this->accountant, $drawer, 'مرة ثانية');
    }

    public function test_cash_from_a_closed_shift_is_not_cancelled_and_nothing_else_changes(): void
    {
        $drawer = $this->spend(['method' => 'drawer_cash', 'shift_id' => (string) $this->shift->id, 'amount' => '45']);
        app(ShiftService::class)->close($this->shift, $this->shift->user->assignRole(DefaultRole::Cashier), '155', '155');

        try {
            $this->expenses->cancel($this->accountant, $drawer, 'سُجّل مرتين');
            $this->fail('Cancelled cash from a closed shift.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('أُغلقت', $exception->errors()['reason'][0]);
        }

        // Cancelling is the only change, at the model and in the database.
        $other = $this->spend();
        $this->expenses->cancel($this->accountant, $other, 'سُجّل مرتين');

        try {
            $other->fresh()?->update(['cancelled_reason' => 'سبب آخر']);
            $this->fail('A cancelled expense changed.');
        } catch (LogicException) {
        }

        try {
            DB::table('expenses')->where('id', $other->id)->update(['cancelled_reason' => 'سبب آخر']);
            $this->fail('The database changed a cancelled expense.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('only be cancelled once', $exception->getMessage());
        }

        $this->assertSame('سُجّل مرتين', $other->fresh()?->cancelled_reason);
    }

    public function test_an_initiative_pays_only_from_the_money_it_has(): void
    {
        $initiative = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $receipts = app(InitiativeReceiptService::class);
        $balances = app(InitiativeBalanceService::class);
        $receipts->receive($this->accountant, $initiative, null, '500', (string) Str::uuid());

        $repair = $this->spend(['category_id' => (string) $this->category('صيانة')->id, 'amount' => '300', 'spent_on' => '2026-12-06', 'initiative_id' => (string) $initiative->id]);
        $this->assertSame('200.00', $balances->moneyOf($initiative));

        try {
            $this->spend(['amount' => '200.01', 'spent_on' => '2026-12-06', 'initiative_id' => (string) $initiative->id]);
            $this->fail('Spent more than the initiative has.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('200.00', $exception->errors()['initiative_id'][0]);
        }

        // The money it was paid from cannot be taken back while it is spent.
        $donation = InitiativeReceipt::query()->where('initiative_id', $initiative->id)->sole();

        try {
            $receipts->cancel($this->accountant, $donation, 'سُجّل خطأ');
            $this->fail('Cancelled money already spent.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->expenses->cancel($this->accountant, $repair, 'دفعها المخبز');
        $this->assertSame('500.00', $balances->moneyOf($initiative));
        $receipts->cancel($this->accountant, $donation->fresh() ?? $donation, 'سُجّل خطأ');
        $this->assertSame('0.00', $balances->moneyOf($initiative));
    }

    public function test_an_initiative_spends_no_money_before_it_arrived(): void
    {
        $initiative = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $receipts = app(InitiativeReceiptService::class);
        $pay = fn (string $amount, string $on): Expense => $this->spend(['amount' => $amount, 'spent_on' => $on, 'initiative_id' => (string) $initiative->id]);

        // 300 arrived on the 3rd and 200 more on the 6th.
        $this->travelTo('2026-12-03 10:00');
        $receipts->receive($this->accountant, $initiative, null, '300', (string) Str::uuid());
        $this->travelTo('2026-12-06 10:00');
        $receipts->receive($this->accountant, $initiative, null, '200', (string) Str::uuid());

        // Before the first money: nothing to pay from.
        try {
            $pay('100', '2026-12-02');
            $this->fail('Spent money before it arrived.');
        } catch (ValidationException $exception) {
            $this->assertSame('لم يكن من مال خبز الشتاء شيء متاح يوم 2 ديسمبر: لا يُصرف مال قبل وصوله. سجّل المصروف بتاريخ وصول المال أو بعده.', $exception->errors()['initiative_id'][0]);
        }

        // On the 4th only the first 300 had come; 250 is fine, then 100 more that day is not.
        $pay('250', '2026-12-04');

        try {
            $pay('100', '2026-12-04');
            $this->fail('Spent more than had arrived by then.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('مال خبز الشتاء يتسع لمصروف بتاريخ 4 ديسمبر حتى '.Money::display('50.00').' فقط', $exception->errors()['initiative_id'][0]);
        }

        // An earlier day may not take what a later expense already counted on.
        try {
            $pay('60', '2026-12-03');
            $this->fail('An earlier expense left the 4th short.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('بتاريخ 3 ديسمبر حتى '.Money::display('50.00'), $exception->errors()['initiative_id'][0]);
        }

        // From the 6th the rest is there; no period report starts below zero.
        $pay('250', '2026-12-06');
        $this->assertSame('0.00', app(InitiativeBalanceService::class)->moneyOf($initiative));
        $report = app(InitiativeReportService::class)->report($initiative, CarbonImmutable::parse('2026-12-05'), CarbonImmutable::parse('2026-12-06'));
        $this->assertSame('50.00', $report['money']['before']);
    }

    public function test_money_spent_before_more_arrived_is_not_taken_back(): void
    {
        $initiative = Initiative::factory()->create();
        $receipts = app(InitiativeReceiptService::class);

        // 500 arrived on the 1st and 1,000 more on the 5th; 400 was spent on the 2nd.
        $this->travelTo('2026-12-01 10:00');
        $first = $receipts->receive($this->accountant, $initiative, null, '500', (string) Str::uuid());
        $this->travelTo('2026-12-05 10:00');
        $later = $receipts->receive($this->accountant, $initiative, null, '1000', (string) Str::uuid());
        $this->spend(['amount' => '400', 'spent_on' => '2026-12-02', 'initiative_id' => (string) $initiative->id]);

        // 1,100 is left, yet without the first the 2nd would have spent money that had not come.
        try {
            $receipts->cancel($this->accountant, $first, 'سُجّل خطأ');
            $this->fail('Took back money spent before more arrived.');
        } catch (ValidationException $exception) {
            $this->assertSame('صُرف من هذا المال، فلا يُلغى استلامه قبل إلغاء مصاريفه.', $exception->errors()['reason'][0]);
        }

        // The later money, spent on nothing, can go.
        $receipts->cancel($this->accountant, $later, 'سُجّل مرتين');
        $this->assertSame('100.00', app(InitiativeBalanceService::class)->moneyOf($initiative));
    }

    public function test_the_initiative_report_shows_what_its_money_was_spent_on(): void
    {
        $initiative = Initiative::factory()->create();
        $this->travelTo('2026-12-01 10:00');
        app(InitiativeReceiptService::class)->receive($this->accountant, $initiative, null, '1000', (string) Str::uuid());
        $this->travelTo('2026-12-06 10:00');
        $this->spend(['category_id' => (string) $this->category('صيانة')->id, 'amount' => '150', 'spent_on' => '2026-12-02', 'initiative_id' => (string) $initiative->id]);
        $this->spend(['category_id' => (string) $this->category('غاز ووقود')->id, 'amount' => '100', 'spent_on' => '2026-12-04', 'initiative_id' => (string) $initiative->id]);
        $this->expenses->cancel($this->accountant, $this->spend(['amount' => '99', 'initiative_id' => (string) $initiative->id]), 'سُجّل مرتين');

        $reports = app(InitiativeReportService::class);
        $whole = $reports->report($initiative, null, now()->toImmutable()->startOfDay());
        $this->assertSame(['before' => '0.00', 'received' => '1000.00', 'spent' => '250.00', 'left' => '750.00'], $whole['money']);
        $this->assertSame([['صيانة', '150.00'], ['غاز ووقود', '100.00']], $whole['spending']->map(fn ($line): array => [$line->category, (string) $line->amount])->all());

        $lastDays = $reports->report($initiative, now()->toImmutable()->setDate(2026, 12, 3)->startOfDay(), now()->toImmutable()->startOfDay());
        $this->assertSame(['before' => '850.00', 'received' => '0.00', 'spent' => '100.00', 'left' => '750.00'], $lastDays['money']);

        $this->actingAs($this->accountant)->get(route('initiatives.report', $initiative))
            ->assertOk()
            ->assertSee(['استلمناه', '1,000.00 شيكل', 'صُرف على صيانة', '150.00 شيكل', '750.00 شيكل']);
    }

    public function test_the_screen_cancels_with_a_reason(): void
    {
        $expense = $this->spend(['note' => 'فاتورة']);

        Livewire::actingAs($this->accountant)->test(Index::class)
            ->call('startCancelling', $expense->id)
            ->set('cancelReason', '')
            ->call('cancel')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'سُجّل مرتين')
            ->call('cancel')
            ->assertHasNoErrors()
            ->assertSee('ملغى: سُجّل مرتين')
            ->assertSee('0.00');

        $this->assertTrue($expense->fresh()?->isCancelled());
    }
}
