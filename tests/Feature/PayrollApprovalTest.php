<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Livewire\Payroll\Draft;
use App\Livewire\Payroll\Show;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\PayrollService;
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

class PayrollApprovalTest extends TestCase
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
        $this->worker = $this->worker('أبو محمد', '100');
    }

    private function worker(string $name, string $dailyWage): Worker
    {
        $worker = Worker::factory()->create(['name' => $name, 'pay_frequency' => PayFrequency::Weekly, 'started_on' => '2026-10-01']);
        $worker->wages()->create(['type' => 'daily', 'amount' => $dailyWage, 'starts_on' => '2026-10-01', 'created_by' => $this->owner->id]);

        return $worker;
    }

    /**
     * @param  list<string>  $days
     */
    private function present(Worker $worker, array $days): void
    {
        foreach ($days as $day) {
            Attendance::create(['worker_id' => $worker->id, 'work_day' => $day, 'status' => 'present', 'recorded_by' => $this->owner->id]);
        }
    }

    private function approve(string $from = '2026-12-05', string $to = '2026-12-11', ?User $by = null, ?string $token = null): Payroll
    {
        return $this->payrolls->approve($by ?? $this->owner, 'weekly', $from, $to, $token ?? (string) Str::uuid());
    }

    private function advance(string $amount, string $installments, string $day = '2026-11-20'): WorkerAdvance
    {
        return app(AdvanceService::class)->give($this->owner, $this->worker, ['amount' => $amount, 'installments' => $installments, 'given_on' => $day, 'method' => 'other_cash'], (string) Str::uuid());
    }

    public function test_approving_freezes_each_line_with_what_it_took_in(): void
    {
        $this->present($this->worker, ['2026-12-05', '2026-12-06', '2026-12-07']);
        $bonus = app(AdjustmentService::class)->record($this->owner, $this->worker, ['kind' => 'bonus', 'amount' => '40', 'applies_on' => '2026-12-08', 'reason' => 'شغل إضافي'], (string) Str::uuid());
        $advance = $this->advance('150', '3');
        $other = $this->worker('خالد', '80');
        $this->present($other, ['2026-12-05']);

        $payroll = $this->approve();

        $this->assertSame([PayFrequency::Weekly, '2026-12-05', '2026-12-11', PayrollStatus::Approved, '370.00', $this->owner->id], [
            $payroll->frequency, $payroll->period_from->toDateString(), $payroll->period_to->toDateString(), $payroll->status, $payroll->total_net, $payroll->approved_by,
        ]);

        $line = $payroll->items()->where('worker_id', $this->worker->id)->sole();
        $this->assertSame([3, 0, 0, 0, 4, '300.00', '40.00', '0.00', '50.00', '290.00'], [
            $line->days_present, $line->days_half, $line->days_leave, $line->days_absent, $line->days_unrecorded,
            $line->wage, $line->bonuses, $line->deductions, $line->advances, $line->net,
        ]);
        $this->assertSame([$bonus->id], $line->adjustments->pluck('id')->all());
        $this->assertSame([[$advance->id, '50.00', '50.00']], $line->advanceDeductions->map(fn ($deduction): array => [$deduction->worker_advance_id, $deduction->due, $deduction->amount])->all());
        $this->assertSame('100.00', app(AdvanceService::class)->outstandingOf($this->worker));

        $log = Activity::where('description', ActivityDescription::PayrollApproved->value)->sole();
        $rows = collect((new ActivityEntry($log))->changes())->keyBy('label');
        $this->assertSame(ActivityLogName::Workers->value, $log->log_name);
        $this->assertSame('مسير أسبوعي، 5 – 11 ديسمبر 2026', (new ActivityEntry($log))->subjectName());
        $this->assertSame(['2', '370.00 ₪', '5 ديسمبر 2026'], [$rows['عدد العمال']['new'], $rows['الإجمالي']['new'], $rows['من']['new']]);
    }

    public function test_the_next_payroll_knows_what_the_last_took_from_an_advance(): void
    {
        $advance = $this->advance('300', '3');

        // Week 1: one day, 100 pays the 100 installment.
        $this->present($this->worker, ['2026-12-05']);
        $this->approve();

        // Week 2: no days, no pay: the second installment is due and nothing is taken.
        $this->travelTo('2026-12-19 10:00');
        $this->approve('2026-12-12', '2026-12-18');
        $this->assertSame('200.00', app(AdvanceService::class)->outstandingOf($this->worker));

        // Week 3: two days, 200: the second installment, missed, and the third.
        $this->travelTo('2026-12-26 10:00');
        $this->present($this->worker, ['2026-12-19', '2026-12-20']);
        $third = $this->approve('2026-12-19', '2026-12-25');

        $this->assertSame(['200.00', '200.00', '0.00'], [
            $third->items()->sole()->advanceDeductions()->sole()->due,
            $third->items()->sole()->advances,
            $third->items()->sole()->net,
        ]);
        $this->assertSame('0.00', app(AdvanceService::class)->outstandingOf($this->worker));
        $this->assertSame(3, $advance->fresh()?->installments);
    }

    public function test_approving_is_refused_when_it_cannot_stand(): void
    {
        $this->present($this->worker, ['2026-12-05']);

        foreach ([
            'not over yet' => fn () => $this->approve('2026-12-12', '2026-12-18'),
            'no such frequency' => fn () => $this->payrolls->approve($this->owner, 'yearly', '2026-12-05', '2026-12-11', (string) Str::uuid()),
            'nobody paid monthly' => fn () => $this->payrolls->approve($this->owner, 'monthly', '2026-11-01', '2026-11-30', (string) Str::uuid()),
        ] as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Approved: {$case}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('period', $exception->errors(), $case);
            }
        }

        $this->approve();

        // The same worker in two payrolls covering the same day.
        try {
            $this->approve('2026-12-01', '2026-12-07');
            $this->fail('A worker was paid twice for the same days.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('أبو محمد (أسبوعي، 5 – 11 ديسمبر 2026)', $exception->errors()['period'][0]);
        }

        // Deductions larger than the pay.
        app(AdjustmentService::class)->record($this->owner, $this->worker, ['kind' => 'deduction', 'amount' => '500', 'applies_on' => '2026-11-30', 'reason' => 'كسر الفرن'], (string) Str::uuid());

        try {
            $this->approve('2026-11-28', '2026-12-04');
            $this->fail('A negative pay was approved.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('الخصومات أكبر من الأجر عند: أبو محمد', $exception->errors()['period'][0]);
        }

        $this->assertSame(1, Payroll::query()->count());
    }

    public function test_on_its_last_day_a_payroll_waits_for_that_day_s_attendance(): void
    {
        // Friday evening, the week's last day: a daily wage is paid at the end of its day.
        $this->travelTo('2026-12-11 19:00');
        $this->present($this->worker, ['2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10']);
        $stopped = $this->worker('خالد', '80');
        $this->present($stopped, ['2026-12-05']);
        $stopped->update(['is_active' => false]);

        try {
            $this->approve();
            $this->fail('Approved before the last day\'s attendance');
        } catch (ValidationException $exception) {
            // Only who can still be recorded holds it: a stopped worker is not on the sheet.
            $this->assertSame(['اليوم آخر يوم في الفترة، ولم يُسجَّل حضوره بعد عند: أبو محمد. سجّله أولاً، أو اعتمد المسير غداً.'], $exception->errors()['period']);
        }

        $this->assertSame(0, Payroll::query()->count());

        Livewire::actingAs($this->owner)->test(Draft::class)
            ->assertSet('to', '2026-12-11')
            ->assertSeeText('اليوم آخر يوم في الفترة: يُعتمد المسير بعد تسجيل حضوره عند أبو محمد، أو غداً.')
            ->assertSeeHtml('href="'.route('attendance').'"')
            ->assertDontSeeHtml('wire:click="approve"');

        $this->present($this->worker, ['2026-12-11']);

        Livewire::actingAs($this->owner)->test(Draft::class)
            ->assertSeeHtml('wire:click="approve"');

        $this->assertSame('700.00', $this->approve()->items()->where('worker_id', $this->worker->id)->sole()->net);
    }

    public function test_only_who_may_approve_approves_and_the_same_request_approves_once(): void
    {
        $this->present($this->worker, ['2026-12-05']);

        try {
            $this->approve(by: $this->accountant);
            $this->fail('An accountant approved without the permission.');
        } catch (AuthorizationException) {
        }

        $this->accountant->givePermissionTo(Permission::ApprovePayroll->value);
        $token = (string) Str::uuid();
        $first = $this->approve(by: $this->accountant, token: $token);

        $this->assertTrue($first->is($this->approve(by: $this->accountant, token: $token)));
        $this->assertSame(1, Payroll::query()->count());
    }

    public function test_an_approved_payroll_does_not_change(): void
    {
        $this->present($this->worker, ['2026-12-05']);
        $this->advance('50', '1');
        $payroll = $this->approve();
        $item = $payroll->items()->sole();

        foreach ([fn () => $item->update(['net' => '1']), fn () => $item->delete(), fn () => $payroll->update(['total_net' => '1']), fn () => $payroll->delete()] as $change) {
            try {
                $change();
                $this->fail('The model changed an approved payroll.');
            } catch (LogicException) {
            }
        }

        foreach ([
            fn () => DB::table('payroll_items')->update(['net' => 1]),
            fn () => DB::table('payroll_advance_deductions')->delete(),
            fn () => DB::table('payrolls')->update(['total_net' => 1]),
            fn () => DB::table('payrolls')->delete(),
        ] as $bypass) {
            try {
                $bypass();
                $this->fail('The database changed an approved payroll.');
            } catch (QueryException $exception) {
                $this->assertMatchesRegularExpression('/payroll\w*: /', $exception->getMessage());
            }
        }

        $this->assertSame('50.00', PayrollItem::query()->sole()->net);
    }

    public function test_the_draft_screen_approves_and_the_payroll_page_shows_it(): void
    {
        $this->present($this->worker, ['2026-12-05', '2026-12-06']);

        // The accountant sees the draft, not the approve button.
        Livewire::actingAs($this->accountant)->test(Draft::class, ['frequency' => 'weekly', 'from' => '2026-12-05', 'to' => '2026-12-11'])
            ->assertSee('أبو محمد')
            ->assertDontSee('اعتماد المسير');

        Livewire::actingAs($this->owner)->test(Draft::class)
            ->assertSee('يُعتمد المسير بعد آخر يوم')
            ->call('shift', -1)
            ->assertSee('اعتماد المسير')
            ->call('approve')
            ->assertRedirect(route('payroll.show', Payroll::query()->sole()));

        $payroll = Payroll::query()->sole();

        Livewire::actingAs($this->owner)->test(Draft::class, ['frequency' => 'weekly', 'from' => '2026-12-05', 'to' => '2026-12-11'])
            ->assertSee('اعتُمد مسير لأيام من هذه الفترة')
            ->assertDontSee('اعتماد المسير؟')
            ->assertSee(['المسيرات المعتمدة', '200.00']);

        Livewire::actingAs($this->accountant)->test(Show::class, ['payroll' => $payroll])
            ->assertSee(['أسبوعي، 5 – 11 ديسمبر 2026', 'أبو محمد', 'حاضر 2', '200.00', 'معتمد']);

        // A refused approval says why, and stays on the page.
        $this->travelTo('2026-12-19 10:00');
        app(AdjustmentService::class)->record($this->owner, $this->worker, ['kind' => 'deduction', 'amount' => '500', 'applies_on' => '2026-12-13', 'reason' => 'كسر الفرن'], (string) Str::uuid());
        Livewire::actingAs($this->owner)->test(Draft::class, ['frequency' => 'weekly', 'from' => '2026-12-12', 'to' => '2026-12-18'])
            ->assertSee('لا يُعتمد: عند أحد العمال خصومات أكبر من أجره')
            ->call('approve')
            ->assertNoRedirect();
        $this->assertSame(1, Payroll::query()->count());

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->actingAs($cashier)->get(route('payroll.show', $payroll))->assertForbidden();
    }
}
