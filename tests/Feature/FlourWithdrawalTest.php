<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Livewire\Flour\Index;
use App\Livewire\Flour\Show;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\FlourWithdrawal;
use App\Models\Invoice;
use App\Models\User;
use App\Services\FlourService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class FlourWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private FlourDeposit $deposit;

    private FlourService $flour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);

        // Paid for: 25 kg of bread owed.
        $this->deposit = FlourDeposit::factory()->active()->create([
            'receipt_number' => 12,
            'customer_id' => Customer::factory()->create(['name' => 'أم محمد', 'phone' => '0599123456'])->id,
        ]);

        $this->flour = app(FlourService::class);
        $this->actingAs($this->cashier);
    }

    private function withdraw(string $kg, ?string $token = null): FlourWithdrawal
    {
        return $this->flour->withdraw($this->deposit, $this->cashier, $kg, $token ?? (string) Str::uuid());
    }

    // ---- The balance --------------------------------------------------------------------

    public function test_bread_is_drawn_down_over_several_days_without_an_invoice(): void
    {
        $this->withdraw('10');
        $this->travel(1)->day();
        $this->withdraw('7.5');

        $deposit = $this->deposit->fresh();
        $this->assertSame('7.500', $deposit->bread_kg_remaining);
        $this->assertSame('17.500', $deposit->breadWithdrawn());
        $this->assertSame(FlourDepositStatus::Active, $deposit->status);
        $this->assertSame(1, Invoice::count());   // only the fee's invoice, from the deposit

        // The balance always equals what was owed minus every withdrawal.
        $this->assertSame(0, bccomp(
            bcsub($deposit->bread_kg_entitled, (string) $deposit->withdrawals()->sum('bread_kg'), 3),
            $deposit->bread_kg_remaining,
            3,
        ));
    }

    public function test_the_last_kilo_closes_the_deposit(): void
    {
        $this->withdraw('25');

        $deposit = $this->deposit->fresh();
        $this->assertSame(FlourDepositStatus::Closed, $deposit->status);
        $this->assertSame('0.000', $deposit->bread_kg_remaining);
        $this->assertNotNull($deposit->closed_at);

        // Nothing more can be drawn from a closed deposit.
        $this->expectException(ValidationException::class);
        $this->withdraw('0.5');
    }

    public function test_never_more_than_the_balance(): void
    {
        $this->withdraw('20');

        try {
            $this->withdraw('5.001');
            $this->fail('More bread was handed out than was owed.');
        } catch (ValidationException $exception) {
            $this->assertSame('الرصيد 5 كغ فقط.', $exception->errors()['bread_kg'][0]);
        }

        $this->assertSame('5.000', $this->deposit->fresh()->bread_kg_remaining);
    }

    public function test_weights_are_validated_and_only_cashiers_hand_out_bread(): void
    {
        foreach (['0', '-1', 'abc', '1.0001'] as $kg) {
            try {
                $this->withdraw($kg);
                $this->fail("Accepted [{$kg}].");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->flour->withdraw($this->deposit, User::factory()->create()->assignRole(DefaultRole::Monitor), '1', (string) Str::uuid());
    }

    public function test_only_an_active_deposit_hands_out_bread(): void
    {
        $unpaid = FlourDeposit::factory()->accepted()->create();

        $this->expectException(ValidationException::class);
        $this->flour->withdraw($unpaid, $this->cashier, '1', (string) Str::uuid());
    }

    public function test_the_same_request_twice_hands_out_bread_once(): void
    {
        $token = (string) Str::uuid();

        $first = $this->withdraw('10', $token);
        $again = $this->withdraw('10', $token);

        $this->assertTrue($again->is($first));
        $this->assertSame('15.000', $this->deposit->fresh()->bread_kg_remaining);
    }

    public function test_a_withdrawal_never_changes_or_disappears(): void
    {
        $withdrawal = $this->withdraw('10');

        foreach ([fn () => $withdrawal->update(['bread_kg' => '1']), fn () => $withdrawal->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A withdrawal changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([fn () => DB::table('flour_withdrawals')->update(['bread_kg' => '1']), fn () => DB::table('flour_withdrawals')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to a withdrawal.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- Finding the deposit ----------------------------------------------------------------

    public function test_a_returning_customer_is_found_by_receipt_phone_or_name(): void
    {
        foreach (['12', '١٢', '0599123', 'أم محمد'] as $search) {
            Livewire::test(Index::class)
                ->set('search', $search)
                ->assertSee('إيصال 12')
                ->assertSee('الرصيد');
        }

        Livewire::test(Index::class)->set('search', '999')->assertSee('لا إيصال يطابق البحث.');

        // Three digits of her phone are not a receipt number: no match by phone.
        Livewire::test(Index::class)->set('search', '123')->assertSee('لا إيصال يطابق البحث.');
    }

    // ---- The screen ---------------------------------------------------------------------------

    public function test_the_cashier_reviews_who_gets_what_then_hands_it_out(): void
    {
        $page = Livewire::test(Show::class, ['deposit' => $this->deposit]);
        $token = $page->get('withdrawToken');

        $page->set('breadKg', '٧٫٥')
            ->call('reviewWithdrawal')
            ->assertHasNoErrors()
            ->assertSee('أم محمد')
            ->assertSee('0599123456')
            ->assertSee('ويبقى')
            ->assertSee('17.5')
            ->assertSee('اسأل الزبون عن اسمه')
            ->call('withdraw')
            ->assertDispatched('toast', message: 'سُلّم 7.5 كغ. الرصيد المتبقي 17.5 كغ.', type: 'success')
            ->assertSet('breadKg', '')
            ->assertSee('السحوبات');

        $this->assertNotSame($token, $page->get('withdrawToken'));
        $this->assertSame('17.500', $this->deposit->fresh()->bread_kg_remaining);
    }

    public function test_the_whole_balance_in_one_tap_closes_the_deposit(): void
    {
        Livewire::test(Show::class, ['deposit' => $this->deposit])
            ->call('takeAll')
            ->assertSet('breadKg', '25')
            ->call('reviewWithdrawal')
            ->call('withdraw')
            ->assertDispatched('toast', message: 'سُلّم 25 كغ، وانتهى الرصيد. أُغلق الإيصال.', type: 'success')
            ->assertDontSee('سحب خبز');
    }

    public function test_the_screen_refuses_more_than_the_balance_and_the_browser_cannot_skip_the_review(): void
    {
        Livewire::test(Show::class, ['deposit' => $this->deposit])
            ->set('breadKg', '30')
            ->call('reviewWithdrawal')
            ->assertHasErrors('breadKg')
            ->set('breadKg', '5')
            ->call('withdraw');   // without the review: nothing happens

        $this->assertSame(0, FlourWithdrawal::count());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Show::class, ['deposit' => $this->deposit])->set('reviewingWithdrawal', true);
    }
}
