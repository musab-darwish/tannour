<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Models\Attendance;
use App\Models\Payroll;
use App\Models\User;
use App\Models\Worker;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\PayrollService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Payslips, read from the frozen payroll.
 */
class PayslipPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private Worker $worker;

    private Worker $other;

    private Payroll $payroll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-12 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $this->worker = $this->worker('أبو محمد');
        $this->other = $this->worker('خالد');

        foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $day) {
            Attendance::create(['worker_id' => $this->worker->id, 'work_day' => $day, 'status' => 'present', 'recorded_by' => $this->owner->id]);
        }

        app(AdjustmentService::class)->record($this->owner, $this->worker, ['kind' => 'bonus', 'amount' => '40', 'applies_on' => '2026-12-08', 'reason' => 'شغل يوم الجمعة'], (string) Str::uuid());
        app(AdjustmentService::class)->record($this->owner, $this->worker, ['kind' => 'deduction', 'amount' => '15', 'applies_on' => '2026-12-09', 'reason' => 'كسر صينية'], (string) Str::uuid());
        $this->advance('150', '3', '2026-11-20');

        $this->payroll = app(PayrollService::class)->approve($this->owner, 'weekly', '2026-12-05', '2026-12-11', (string) Str::uuid());
    }

    private function worker(string $name): Worker
    {
        $worker = Worker::factory()->create(['name' => $name, 'job' => 'خباز', 'pay_frequency' => PayFrequency::Weekly, 'started_on' => '2026-10-01']);
        $worker->wages()->create(['type' => 'daily', 'amount' => '100', 'starts_on' => '2026-10-01', 'created_by' => $this->owner->id]);

        return $worker;
    }

    private function advance(string $amount, string $installments, string $day): void
    {
        app(AdvanceService::class)->give($this->owner, $this->worker, ['amount' => $amount, 'installments' => $installments, 'given_on' => $day, 'method' => 'other_cash'], (string) Str::uuid());
    }

    public function test_a_payslip_shows_how_the_net_was_reached_and_what_is_still_owed(): void
    {
        // An advance given after the period does not change what the slip says is owed.
        $this->advance('500', '5', '2026-12-12');

        $this->actingAs($this->accountant)->get(route('payroll.payslips', $this->payroll))
            ->assertOk()
            ->assertSeeInOrder(['قسيمة راتب', 'أبو محمد', 'مسير أسبوعي، 5 – 11 ديسمبر 2026', 'حاضر 3، بلا حضور مسجل 4'])
            ->assertSeeInOrder(['أجر الحضور', '300.00 شيكل', 'مكافأة: شغل يوم الجمعة', '+ 40.00 شيكل', 'خصم: كسر صينية', '− 15.00 شيكل', 'قسط سلفة 150.00 شيكل', '− 50.00 شيكل', 'الصافي', '275.00 شيكل'])
            ->assertSee('بقي عليه من السلف بعد هذا المسير: <strong>100.00 شيكل</strong>', false)
            ->assertSee('لم يُصرف بعد.')
            ->assertSee('استلمت المبلغ أعلاه:')
            ->assertSee('خالد');
    }

    public function test_one_workers_payslip_and_the_payment_once_paid(): void
    {
        app(PayrollService::class)->pay($this->accountant, $this->payroll, ['method' => 'transfer', 'paid_on' => '2026-12-12', 'reference' => '5521'], (string) Str::uuid());

        $this->actingAs($this->accountant)->get(route('payroll.payslips', ['payroll' => $this->payroll, 'worker' => $this->other->id]))
            ->assertOk()
            ->assertSee('خالد')
            ->assertDontSee('أبو محمد')
            ->assertSee('صُرف في 12 ديسمبر 2026، تحويل 5521.');

        $this->actingAs($this->accountant)->get(route('payroll.payslips', ['payroll' => $this->payroll, 'worker' => 999]))->assertNotFound();
    }

    public function test_a_cancelled_payroll_has_no_payslips_and_others_may_not_print_them(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->actingAs($cashier)->get(route('payroll.payslips', $this->payroll))->assertForbidden();

        app(PayrollService::class)->cancel($this->owner, $this->payroll, 'حضور سُجّل خطأ');
        $this->actingAs($this->owner)->get(route('payroll.payslips', $this->payroll))->assertNotFound();
    }
}
