<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\DefaultRole;
use App\Enums\PayFrequency;
use App\Enums\WageType;
use App\Livewire\Workers\Editor;
use App\Livewire\Workers\Index;
use App\Models\Activity;
use App\Models\User;
use App\Models\Worker;
use App\Services\WorkerService;
use App\Support\ActivityEntry;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class WorkerTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private WorkerService $workers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-06 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->workers = app(WorkerService::class);
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function hire(array $overrides = []): Worker
    {
        return $this->workers->create($this->accountant, [
            'name' => 'أبو محمد',
            'phone' => '',
            'job' => 'خبّاز',
            'started_on' => '2026-11-01',
            'pay_frequency' => 'weekly',
            'wage_type' => 'daily',
            'wage' => '80',
            ...$overrides,
        ]);
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    public function test_a_worker_starts_with_a_wage_from_the_first_day(): void
    {
        $worker = $this->hire(['name' => '  أبو   محمد ', 'phone' => '٠٥٩٩-١٢٣ ٤٥٦', 'wage' => '٧٥٫٥']);

        $this->assertSame(['أبو محمد', '0599123456', PayFrequency::Weekly], [$worker->name, $worker->phone, $worker->pay_frequency]);

        $wage = $worker->wages()->sole();
        $this->assertSame([WageType::Daily, '75.50', '2026-11-01', $this->accountant->id], [$wage->type, $wage->amount, $wage->starts_on->toDateString(), $wage->created_by]);
        $this->assertNull($worker->wageOn($this->day('2026-10-31')));
        $this->assertSame('75.50 ₪ لليوم', $worker->wageOn($this->day('2026-11-01'))?->label());
    }

    public function test_a_raise_leaves_the_days_before_it_on_the_old_wage(): void
    {
        $worker = $this->hire();

        $this->workers->setWage($this->accountant, $worker, 'weekly', '600', '2026-12-01');

        $this->assertSame('80.00', $worker->wageOn($this->day('2026-11-30'))?->amount);
        $this->assertSame([WageType::Weekly, '600.00'], [$worker->wageOn($this->day('2026-12-01'))?->type, $worker->wageOn($this->day('2026-12-01'))?->amount]);

        // A list loads every worker's wages at once: it must read the same.
        $loaded = Worker::query()->with('wages')->findOrFail($worker->id);
        $this->assertSame('80.00', $loaded->wageOn($this->day('2026-11-30'))?->amount);
        $this->assertSame('600.00', $loaded->wageOn($this->day('2026-12-05'))?->amount);
    }

    public function test_a_wrong_wage_is_fixed_by_a_new_one_from_the_same_day(): void
    {
        $worker = $this->hire();

        $this->workers->setWage($this->accountant, $worker, 'daily', '800', '2026-12-01');
        $this->workers->setWage($this->accountant, $worker, 'daily', '85', '2026-12-01');

        $this->assertSame('85.00', $worker->wageOn($this->day('2026-12-01'))?->amount);
        $this->assertSame('85.00', Worker::query()->with('wages')->findOrFail($worker->id)->wageOn($this->day('2026-12-01'))?->amount);
        $this->assertSame(3, $worker->wages()->count());
    }

    public function test_a_saved_wage_is_never_changed_or_deleted(): void
    {
        $wage = $this->hire()->wages()->sole();

        foreach ([fn () => $wage->update(['amount' => '1']), fn () => $wage->delete()] as $change) {
            try {
                $change();
                $this->fail('The model changed a saved wage.');
            } catch (LogicException) {
            }
        }

        foreach ([
            fn () => DB::table('worker_wages')->update(['amount' => '1']),
            fn () => DB::table('worker_wages')->delete(),
        ] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to a saved wage.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }

        $this->assertSame('80.00', $wage->fresh()?->amount);
    }

    public function test_wrong_input_is_refused(): void
    {
        $cases = [
            'name' => ['name' => 'أ'],
            'phone' => ['phone' => 'abc'],
            'job' => ['job' => ''],
            'started_on' => ['started_on' => '2026-02-30'],
            'pay_frequency' => ['pay_frequency' => 'yearly'],
            'wage_type' => ['wage_type' => 'piece'],
            'wage' => ['wage' => '0'],
        ];

        foreach ($cases as $field => $input) {
            try {
                $this->hire(['name' => "عامل {$field}", ...$input]);
                $this->fail("Accepted a wrong {$field}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        foreach (['-5', '12.345', '1e3', ''] as $amount) {
            try {
                $this->workers->setWage($this->accountant, $this->hire(['name' => 'عامل '.md5($amount)]), 'daily', $amount, '2026-12-01');
                $this->fail("Accepted the wage «{$amount}».");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('wage', $exception->errors());
            }
        }

        $this->assertSame(0, Worker::query()->whereLike('name', 'عامل %')->whereDoesntHave('wages')->count());
    }

    public function test_names_are_unique_however_they_are_spaced(): void
    {
        $this->hire();

        $this->expectException(ValidationException::class);
        $this->hire(['name' => 'أبو  محمد ']);
    }

    public function test_the_start_cannot_move_before_the_first_wage(): void
    {
        $worker = $this->hire();
        $input = ['name' => 'أبو محمد', 'phone' => '', 'job' => 'عجّان', 'started_on' => '2026-10-15', 'pay_frequency' => 'monthly'];

        try {
            $this->workers->update($this->accountant, $worker, $input);
            $this->fail('Moved the start to days with no wage.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('started_on', $exception->errors());
        }

        $this->workers->setWage($this->accountant, $worker, 'daily', '80', '2026-10-15');
        $this->workers->update($this->accountant, $worker, $input);

        $this->assertSame(['عجّان', '2026-10-15', PayFrequency::Monthly], [$worker->fresh()?->job, $worker->fresh()?->started_on->toDateString(), $worker->fresh()?->pay_frequency]);
    }

    public function test_a_worker_is_stopped_and_brought_back_never_deleted(): void
    {
        $worker = $this->hire();

        $this->workers->setActive($this->accountant, $worker, false);
        $this->assertFalse(Worker::query()->active()->whereKey($worker->id)->exists());

        $this->workers->setActive($this->accountant, $worker, true);
        $this->assertTrue($worker->fresh()?->is_active);

        $this->expectException(LogicException::class);
        $worker->delete();
    }

    public function test_only_who_manages_payroll_touches_workers(): void
    {
        $worker = $this->hire();

        foreach ([DefaultRole::Cashier, DefaultRole::Monitor] as $role) {
            $user = User::factory()->create()->assignRole($role);

            foreach ([
                fn () => $this->workers->create($user, ['name' => 'غريب']),
                fn () => $this->workers->update($user, $worker, []),
                fn () => $this->workers->setActive($user, $worker, false),
                fn () => $this->workers->setWage($user, $worker, 'daily', '999', '2026-12-01'),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail("{$role->value} changed a worker.");
                } catch (AuthorizationException) {
                }
            }

            $this->actingAs($user)->get(route('workers.index'))->assertForbidden();
            $this->actingAs($user)->get(route('workers.edit', $worker))->assertForbidden();
        }

        $this->assertSame(['80.00'], $worker->wages()->pluck('amount')->all());
    }

    public function test_the_log_tells_who_hired_whom_and_every_wage(): void
    {
        $worker = $this->hire();
        $this->workers->setWage($this->accountant, $worker, 'weekly', '600', '2026-12-01');

        $this->assertSame(ActivityLogName::Workers->value, Activity::where('description', ActivityDescription::WorkerCreated->value)->sole()->log_name);

        $raise = new ActivityEntry(Activity::where('description', ActivityDescription::WageSet->value)->latest('id')->firstOrFail());
        $this->assertSame('أبو محمد', $raise->subjectName());

        $rows = collect($raise->changes())->keyBy('label');
        $this->assertSame(['80.00 ₪', '600.00 ₪'], [$rows['الأجر']['old'], $rows['الأجر']['new']]);
        $this->assertSame(['يومي', 'أسبوعي'], [$rows['نوع الأجر']['old'], $rows['نوع الأجر']['new']]);
        $this->assertSame('1 ديسمبر 2026', $rows['يبدأ من']['new']);
    }

    public function test_the_screens_add_a_worker_and_raise_their_wage(): void
    {
        Livewire::actingAs($this->accountant)->test(Editor::class)
            ->set('form.name', 'سامي')
            ->set('form.job', 'بائع')
            ->set('form.wage', '')
            ->call('save')
            ->assertHasErrors('form.wage')
            ->set('form.wage', '70')
            ->call('save')
            ->assertRedirect(route('workers.index'));

        $worker = Worker::query()->where('name', 'سامي')->sole();
        $this->assertSame(['2026-12-06', '70.00'], [$worker->started_on->toDateString(), $worker->wageOn($this->day('2026-12-06'))?->amount]);

        Livewire::actingAs($this->accountant)->test(Editor::class, ['worker' => $worker])
            ->assertSee('70.00')
            ->set('newWage', '٩٠')
            ->set('newWageFrom', '2026-12-10')
            ->call('changeWage')
            ->assertHasNoErrors()
            ->assertSee('لاحقاً');

        $this->assertSame(['70.00', '90.00'], [$worker->wageOn($this->day('2026-12-09'))?->amount, $worker->wageOn($this->day('2026-12-10'))?->amount]);

        Livewire::actingAs($this->accountant)->test(Index::class)
            ->assertSee(['سامي', 'بائع', '70.00', 'أسبوعياً'])
            ->call('setActive', $worker->id, false)
            ->assertSee('متوقف');
    }
}
