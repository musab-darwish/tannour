<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Enums\Permission;
use App\Livewire\Flour\Show;
use App\Models\Activity;
use App\Models\FlourDeposit;
use App\Models\FlourWithdrawal;
use App\Models\FlourWithdrawalReversal;
use App\Models\User;
use App\Services\FlourService;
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

class FlourWithdrawalCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private FlourDeposit $deposit;

    private FlourService $flour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->deposit = FlourDeposit::factory()->active()->create();   // 25 kg owed
        $this->flour = app(FlourService::class);
    }

    private function withdraw(string $kg): FlourWithdrawal
    {
        return $this->flour->withdraw($this->deposit, $this->cashier, $kg, (string) Str::uuid());
    }

    public function test_a_wrong_withdrawal_gives_its_bread_back_and_stays_on_record(): void
    {
        $wrong = $this->withdraw('10');   // 1 was meant

        $this->flour->correctWithdrawal($wrong, $this->owner, '9', 'كُتب 10 بدل 1');

        $this->assertSame('24.000', $this->deposit->fresh()->bread_kg_remaining);
        $this->assertSame('10.000', $wrong->fresh()->bread_kg);   // the withdrawal itself is untouched
        $this->assertSame('9.000', $wrong->reversal->bread_kg);
    }

    public function test_a_deposit_closed_by_the_mistake_opens_again(): void
    {
        $wrong = $this->withdraw('25');
        $this->assertSame(FlourDepositStatus::Closed, $this->deposit->fresh()->status);

        $this->flour->correctWithdrawal($wrong, $this->owner, '20', 'كان المطلوب 5 فقط');

        $deposit = $this->deposit->fresh();
        $this->assertSame(FlourDepositStatus::Active, $deposit->status);
        $this->assertNull($deposit->closed_at);
        $this->assertSame('20.000', $deposit->bread_kg_remaining);

        // And bread can be drawn from it again.
        $this->withdraw('5');
        $this->assertSame('15.000', $deposit->fresh()->bread_kg_remaining);
    }

    public function test_never_more_than_was_taken_and_only_once(): void
    {
        $wrong = $this->withdraw('10');

        try {
            $this->flour->correctWithdrawal($wrong, $this->owner, '10.001', 'سبب واضح');
            $this->fail('More was given back than was taken.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('10 كغ', $exception->errors()['bread_kg'][0]);
        }

        $this->flour->correctWithdrawal($wrong, $this->owner, '10', 'سبب واضح');

        $this->expectException(ValidationException::class);
        $this->flour->correctWithdrawal($wrong, $this->owner, '1', 'مرة أخرى');
    }

    public function test_it_needs_the_permission_and_a_reason(): void
    {
        $wrong = $this->withdraw('10');

        try {
            $this->flour->correctWithdrawal($wrong, $this->owner, '9', 'خطأ');
            $this->fail('Corrected without a real reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        try {
            $this->flour->correctWithdrawal($wrong, $this->cashier, '9', 'كُتب 10 بدل 1');
            $this->fail('A cashier corrected a withdrawal.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Granted to one person, it works for them.
        $this->cashier->givePermissionTo(Permission::CorrectFlourWithdrawals);
        $this->flour->correctWithdrawal($wrong, $this->cashier->fresh(), '9', 'كُتب 10 بدل 1');

        $this->assertSame(1, FlourWithdrawalReversal::count());
    }

    public function test_the_correction_is_logged_and_never_changes(): void
    {
        $reversal = $this->flour->correctWithdrawal($this->withdraw('10'), $this->owner, '9', 'كُتب 10 بدل 1');

        $rows = collect((new ActivityEntry(Activity::where('description', ActivityDescription::FlourWithdrawalCorrected->value)->sole()))->changes())->keyBy('label');
        $this->assertSame(['10 كغ', '1 كغ'], [$rows['وزن السحب']['old'], $rows['وزن السحب']['new']]);
        $this->assertSame('كُتب 10 بدل 1', $rows['السبب']['new']);

        $this->expectException(QueryException::class);
        DB::table('flour_withdrawal_reversals')->where('id', $reversal->id)->update(['bread_kg' => '10']);
    }

    public function test_the_balance_always_equals_owed_minus_withdrawn_plus_corrected(): void
    {
        $this->withdraw('3');
        $wrong = $this->withdraw('12');
        $this->flour->correctWithdrawal($wrong, $this->owner, '10', 'كُتب 12 بدل 2');
        $this->withdraw('4');

        $deposit = $this->deposit->fresh();
        $withdrawn = (string) $deposit->withdrawals()->sum('bread_kg');
        $corrected = (string) FlourWithdrawalReversal::query()->sum('bread_kg');

        $this->assertSame('16.000', $deposit->bread_kg_remaining);   // 25 − 3 − 12 + 10 − 4
        $this->assertSame(0, bccomp(bcadd(bcsub($deposit->bread_kg_entitled, $withdrawn, 3), $corrected, 3), $deposit->bread_kg_remaining, 3));
    }

    // ---- The screen -----------------------------------------------------------------------

    public function test_the_owner_corrects_from_the_deposit_page_and_others_cannot(): void
    {
        $wrong = $this->withdraw('10');

        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $this->deposit])
            ->assertDontSeeHtml('wire:click="startCorrecting')
            ->call('startCorrecting', $wrong->id)
            ->assertForbidden();

        Livewire::actingAs($this->owner)->test(Show::class, ['deposit' => $this->deposit])
            ->call('startCorrecting', $wrong->id)
            ->assertSet('correctingId', $wrong->id)
            ->assertSet('correctionKg', '10')
            ->set('correctionKg', '٩')
            ->set('correctionReason', 'كُتب 10 بدل 1')
            ->call('correct')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'أُعيد 9 كغ إلى الرصيد. الرصيد الآن 24 كغ.', type: 'success')
            ->assertSee('صُحّح: أُعيد')
            ->assertSee('أبو خالد');
    }

    public function test_a_withdrawal_from_another_deposit_cannot_be_corrected_here(): void
    {
        $other = FlourDeposit::factory()->active()->create();
        $elsewhere = $this->flour->withdraw($other, $this->cashier, '5', (string) Str::uuid());

        Livewire::actingAs($this->owner)->test(Show::class, ['deposit' => $this->deposit])
            ->call('startCorrecting', $elsewhere->id)
            ->assertSet('correctingId', null);
    }
}
