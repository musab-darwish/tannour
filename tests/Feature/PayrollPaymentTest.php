<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Payroll\Show;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\Shift;
use App\Models\User;
use App\Models\Worker;
use App\Services\ExpenseService;
use App\Services\PayrollService;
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
use Tests\TestCase;

/**
 * Paying an approved payroll all at once, as one payroll expense, and
 * undoing a wrong payment.
 */
class PayrollPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private PayrollService $payrolls;

    private Worker $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-12 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->payrolls = app(PayrollService::class);

        $this->worker = Worker::factory()->create(['pay_frequency' => PayFrequency::Weekly, 'started_on' => '2026-10-01']);
        $this->worker->wages()->create(['type' => 'daily', 'amount' => '100', 'starts_on' => '2026-10-01', 'created_by' => $this->owner->id]);
    }

    /** The week of 5 to 11 December, approved today with this many days present (100 each). */
    private function approved(int $days = 3): Payroll
    {
        foreach (array_slice(['2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08'], 0, $days) as $day) {
            Attendance::create(['worker_id' => $this->worker->id, 'work_day' => $day, 'status' => 'present', 'recorded_by' => $this->owner->id]);
        }

        return $this->payrolls->approve($this->owner, 'weekly', '2026-12-05', '2026-12-11', (string) Str::uuid());
    }

    /**
     * @param  array<string, string>  $input
     */
    private function pay(Payroll $payroll, array $input = ['method' => 'other_cash', 'paid_on' => '2026-12-12'], ?User $by = null, ?string $token = null): Payroll
    {
        return $this->payrolls->pay($by ?? $this->accountant, $payroll, $input, $token ?? (string) Str::uuid());
    }

    private function assertRefused(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected a refusal on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    public function test_paying_records_one_payroll_expense_and_marks_it_paid(): void
    {
        $payroll = $this->approved();

        $this->assertRefused('paid_on', fn () => $this->pay($payroll, ['method' => 'other_cash', 'paid_on' => '2026-12-11']));
        $this->assertRefused('paid_on', fn () => $this->pay($payroll, ['method' => 'other_cash', 'paid_on' => '2026-12-13']));
        $this->assertRefused('reference', fn () => $this->pay($payroll, ['method' => 'transfer', 'paid_on' => '2026-12-12']));

        $paid = $this->pay($payroll, ['method' => 'transfer', 'paid_on' => '2026-12-12', 'reference' => 'tr-٧٧١']);

        $this->assertSame([PayrollStatus::Paid, $this->accountant->id], [$paid->status, $paid->paid_by]);

        $expense = Expense::query()->sole();
        $this->assertTrue($expense->category->is_payroll);
        $this->assertSame(['300.00', '2026-12-12', SupplierPaymentMethod::Transfer, 'TR771', $payroll->id, 'مسير أسبوعي، 5 – 11 ديسمبر 2026'], [
            $expense->amount, $expense->spent_on->toDateString(), $expense->method, $expense->reference, $expense->payroll_id, $expense->note,
        ]);

        $log = Activity::where('description', ActivityDescription::PayrollPaid->value)->sole();
        $rows = collect((new ActivityEntry($log))->changes())->keyBy('label');
        $this->assertSame(['300.00 ₪', 'TR771'], [$rows['المبلغ']['new'], $rows['رقم الحوالة']['new']]);
    }

    public function test_paying_from_a_drawer_is_today_and_only_what_it_holds(): void
    {
        $payroll = $this->approved();
        $shift = Shift::factory()->create();   // 200 in the drawer

        $this->assertRefused('shift', fn () => $this->pay($payroll, ['method' => 'drawer_cash', 'shift_id' => (string) $shift->id]));

        $shift = Shift::factory()->create(['opening_cash' => '500.00']);
        $this->pay($payroll, ['method' => 'drawer_cash', 'shift_id' => (string) $shift->id, 'paid_on' => '2026-12-01']);

        $expense = Expense::query()->sole();
        $this->assertSame([$shift->id, '2026-12-12'], [$expense->shift_id, $expense->spent_on->toDateString()]);
        $this->assertSame('200.00', app(ShiftService::class)->expectedCash($shift));
    }

    public function test_a_payroll_is_paid_once(): void
    {
        $payroll = $this->approved();
        $token = (string) Str::uuid();

        $this->pay($payroll, token: $token);
        $this->assertSame(PayrollStatus::Paid, $this->pay($payroll, token: $token)->status);
        $this->assertRefused('payment', fn () => $this->pay($payroll));
        $this->assertSame(1, Expense::count());

        // Nor by going around the service.
        $this->expectException(QueryException::class);
        DB::table('expenses')->insert([
            ...Expense::query()->sole()->only(['expense_category_id', 'amount', 'spent_on', 'method', 'payroll_id', 'recorded_by']),
            'request_token' => (string) Str::uuid(),
        ]);
    }

    public function test_a_payroll_of_nothing_is_marked_paid_without_an_expense(): void
    {
        $payroll = $this->approved(0);

        $this->assertSame('0.00', $payroll->total_net);
        $this->assertSame(PayrollStatus::Paid, $this->pay($payroll, [])->status);
        $this->assertSame(0, Expense::count());

        $this->payrolls->cancelPayment($this->owner, $payroll, 'صُرف خطأ');
        $this->assertSame(PayrollStatus::Approved, $payroll->fresh()?->status);
    }

    public function test_a_wrong_payment_is_undone_by_whoever_approves_and_the_payroll_paid_again(): void
    {
        $payroll = $this->approved();
        $this->pay($payroll);

        $this->assertRefused('reason', fn () => $this->payrolls->cancel($this->owner, $payroll, 'حضور سُجّل خطأ'));
        $this->assertRefused('reason', fn () => app(ExpenseService::class)->cancel($this->owner, Expense::query()->sole(), 'سُجّل خطأ'));

        try {
            $this->payrolls->cancelPayment($this->accountant, $payroll, 'صُرف خطأ');
            $this->fail('The accountant may not undo a payment.');
        } catch (AuthorizationException) {
        }

        $this->assertRefused('reason', fn () => $this->payrolls->cancelPayment($this->owner, $payroll, 'خطأ'));

        $undone = $this->payrolls->cancelPayment($this->owner, $payroll, 'صُرف بالطريقة الخطأ');
        $this->assertSame([PayrollStatus::Approved, null, null], [$undone->status, $undone->paid_at, $undone->paid_by]);
        $this->assertSame('صُرف بالطريقة الخطأ', Expense::query()->sole()->cancelled_reason);
        $this->assertSame(1, Activity::where('description', ActivityDescription::PayrollPaymentCancelled->value)->count());
        $this->assertRefused('reason', fn () => $this->payrolls->cancelPayment($this->owner, $payroll, 'صُرف خطأ'));

        // Paid again, then (undone again) cancelled.
        $this->pay($payroll, ['method' => 'other_cash', 'paid_on' => '2026-12-12']);
        $this->assertSame(2, Expense::count());
        $this->payrolls->cancelPayment($this->owner, $payroll, 'صُرف خطأ مرة ثانية');
        $this->assertSame(PayrollStatus::Cancelled, $this->payrolls->cancel($this->owner, $payroll, 'حضور سُجّل خطأ')->status);
        $this->assertRefused('payment', fn () => $this->pay($payroll));
    }

    public function test_a_payment_from_a_closed_drawer_is_not_undone(): void
    {
        $payroll = $this->approved();
        $shift = Shift::factory()->create(['opening_cash' => '500.00']);
        $this->pay($payroll, ['method' => 'drawer_cash', 'shift_id' => (string) $shift->id]);

        DB::table('shifts')->where('id', $shift->id)->update([
            'closed_at' => now(), 'closed_by' => $shift->user_id, 'counted_cash' => '200.00', 'expected_cash' => '200.00', 'difference' => '0.00', 'cash_left' => '200.00',
        ]);

        $this->assertRefused('reason', fn () => $this->payrolls->cancelPayment($this->owner, $payroll, 'صُرف خطأ'));
    }

    public function test_the_payroll_screen_pays_and_undoes(): void
    {
        $payroll = $this->approved();

        Livewire::actingAs($this->accountant)->test(Show::class, ['payroll' => $payroll])
            ->assertDontSee('إلغاء المسير')
            ->call('startPaying')
            ->assertSet('payMethod', 'other_cash')
            ->set('payMethod', 'transfer')
            ->call('pay')
            ->assertHasErrors('payReference')
            ->set('payReference', '5521')
            ->call('pay')
            ->assertHasNoErrors()
            ->assertSet('form', '')
            ->assertSee('مصروف')
            ->assertDontSee('إلغاء الصرف');

        Livewire::actingAs($this->owner)->test(Show::class, ['payroll' => $payroll])
            ->call('startUndoingPayment')
            ->set('cancelReason', 'صُرف بالطريقة الخطأ')
            ->call('undoPayment')
            ->assertHasNoErrors()
            ->assertSee('صرف ملغى')
            ->assertSee('صرف المسير');

        $this->assertSame(PayrollStatus::Approved, $payroll->fresh()?->status);
    }

    public function test_the_payroll_table_lets_a_payroll_move_only_as_the_service_moves_it(): void
    {
        $payroll = $this->approved();
        $this->pay($payroll);

        $this->expectException(QueryException::class);
        DB::table('payrolls')->where('id', $payroll->id)->update([
            'status' => 'cancelled', 'paid_at' => null, 'paid_by' => null,
            'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'من خلف الخدمة',
        ]);
    }
}
