<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\SettingKey;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Purchases\Create;
use App\Livewire\Purchases\Daily;
use App\Livewire\Purchases\Index;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Services\SupplierPaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DailyPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Shift $shift;

    private Supplier $general;

    private Material $yeast;

    private PurchaseService $purchases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = Shift::factory()->for($this->cashier)->create();   // 200 in the drawer
        $this->general = Supplier::query()->where('name', 'مشتريات نقدية متفرقة')->sole();
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->yeast = app(MaterialService::class)->create($owner, 'خميرة', 'kg', '0');
        $this->purchases = app(PurchaseService::class);
    }

    /**
     * @param  list<array{material_id: int|string, quantity: string, total: string}>|null  $lines
     */
    private function buy(string $total = '45', ?User $by = null, ?string $token = null, ?array $lines = null): Purchase
    {
        return $this->purchases->recordDaily(
            $by ?? $this->cashier,
            $this->general,
            $lines ?? [['material_id' => $this->yeast->id, 'quantity' => '5', 'total' => $total]],
            $token ?? (string) Str::uuid(),
        );
    }

    /**
     * @param  array<string, string>  $changes
     */
    private function setting(array $changes): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, ...$changes], User::factory()->create()->assignRole(DefaultRole::Owner));
    }

    public function test_past_midnight_a_daily_purchase_is_dated_by_the_working_day_of_its_drawer(): void
    {
        // An evening shift still open at half past midnight: its working day is the 10th until 04:00.
        $this->travelTo(Carbon::parse('2026-12-10 20:00', 'Asia/Gaza'));
        $evening = User::factory()->create(['name' => 'رنا'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($evening)->create(['opened_at' => now()]);
        $this->travelTo(Carbon::parse('2026-12-11 00:30', 'Asia/Gaza'));

        $this->assertSame('2026-12-10', $this->buy(by: $evening)->purchased_on->toDateString());

        // A supplier's paper is entered on the same working day by default.
        Livewire::actingAs(User::factory()->create()->assignRole(DefaultRole::Owner))->test(Create::class)
            ->assertSet('purchasedOn', '2026-12-10');
    }

    public function test_a_daily_purchase_is_bought_paid_from_the_drawer_and_stocked_at_once(): void
    {
        $purchase = $this->buy('45');

        $this->assertTrue($purchase->is_daily);
        $this->assertTrue($purchase->purchased_on->isToday());
        $this->assertSame(InvoiceStatus::Paid, $purchase->status);
        $this->assertSame('45.00', $purchase->paid);

        $payment = SupplierPayment::query()->sole();
        $this->assertSame(SupplierPaymentMethod::DrawerCash, $payment->method);
        $this->assertSame($this->shift->id, $payment->shift_id);
        $this->assertSame($this->cashier->id, $payment->recorded_by);

        $this->assertSame('5.000', app(StockService::class)->balance($this->yeast));
        $this->assertSame('155.00', app(ShiftService::class)->expectedCash($this->shift->fresh()));
    }

    public function test_the_same_request_twice_buys_once(): void
    {
        $token = (string) Str::uuid();

        $this->assertTrue($this->buy(token: $token)->is($this->buy(token: $token)));
        $this->assertSame(1, Purchase::count());
        $this->assertSame(1, SupplierPayment::count());
    }

    public function test_what_a_daily_purchase_may_not_do_leaves_nothing_behind(): void
    {
        $leftOverCashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($leftOverCashier)->openedAt(now()->subDay())->create();

        $attempts = [
            'over the limit (200)' => fn () => $this->buy('200.01'),
            'nothing' => fn () => $this->buy('0'),
            'without a shift' => fn () => $this->buy(by: User::factory()->create()->assignRole(DefaultRole::Cashier)),
            'from a left-over shift' => fn () => $this->buy(by: $leftOverCashier),
        ];

        foreach ($attempts as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Bought {$case}.");
            } catch (ValidationException) {
            }
        }

        // The limit is a setting; the drawer still holds only 200.
        $this->setting([SettingKey::MaxCashierPurchase->value => '500']);

        try {
            $this->buy('250');
            $this->fail('Paid more than the drawer holds.');
        } catch (ValidationException) {
        }

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, SupplierPayment::count());
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(1, $this->buy('150')->number);   // no number was used up
    }

    public function test_a_limit_of_zero_stops_daily_purchases(): void
    {
        $this->setting([SettingKey::MaxCashierPurchase->value => '0']);

        $this->expectException(ValidationException::class);
        $this->buy('1');
    }

    public function test_only_who_buys_daily_does_it_and_only_for_their_own_purchase(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        try {
            $this->buy(by: $accountant);
            $this->fail('Someone without daily purchases bought from a drawer.');
        } catch (AuthorizationException) {
        }

        // The drawer payment is for a daily purchase that cashier just recorded, from their own shift.
        $notDaily = $this->purchases->record(User::factory()->create()->assignRole(DefaultRole::Owner), $this->general, today()->toDateString(), [
            ['material_id' => $this->yeast->id, 'quantity' => '1', 'total' => '10'],
        ], (string) Str::uuid());

        $this->expectException(ValidationException::class);
        app(SupplierPaymentService::class)->payDailyPurchase($this->cashier, $notDaily, $this->shift);
    }

    public function test_a_daily_purchase_stays_daily(): void
    {
        $purchase = $this->buy();

        $this->expectException(QueryException::class);
        DB::table('purchases')->where('id', $purchase->id)->update(['is_daily' => false]);
    }

    public function test_the_cashier_reviews_then_buys_from_the_shift_page(): void
    {
        $this->actingAs($this->cashier)->get(route('shift'))->assertSee('شراء يومي')->assertSee(route('purchases.daily'));

        $page = Livewire::actingAs($this->cashier)->test(Daily::class)
            ->assertSee(['في درجك الآن', '200.00'])
            ->call('review')
            ->assertHasErrors('supplierId')
            ->set('supplierId', (string) $this->general->id)
            ->set('lines.0.material_id', (string) $this->yeast->id)
            ->set('lines.0.quantity', '5')
            ->set('lines.0.total', '250')
            ->call('review')
            ->assertHasErrors('lines')   // over the limit
            ->set('lines.0.total', '45')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSee(['مراجعة الشراء', '45.00', 'فيبقى فيه', '155.00']);

        $this->assertSame(0, Purchase::count());

        $page->call('save')->assertRedirect(route('shift'));

        $this->assertTrue(Purchase::query()->sole()->is_daily);
        $this->actingAs($this->cashier)->get(route('shift'))->assertSee('دُفع للمورد مشتريات نقدية متفرقة');
    }

    public function test_the_cashier_sees_what_they_bought_in_this_shift(): void
    {
        // Bought before this shift opened (at 06:00), and by a colleague: not theirs to see here.
        $this->travelTo(today()->setTime(5, 0));
        $this->buy('12');
        $this->travelTo(today()->setTime(10, 0));
        $colleague = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($colleague)->create();
        $this->buy('31', $colleague);

        Livewire::actingAs($this->cashier)->test(Daily::class)->assertDontSeeText('ما اشتريته في هذه الوردية');

        $this->buy('45');

        Livewire::actingAs($this->cashier)->test(Daily::class)
            ->assertSeeText('ما اشتريته في هذه الوردية')
            ->assertSeeTextInOrder(['مشتريات نقدية متفرقة', '45.00', 'خميرة 5 كغ'])
            ->assertDontSeeText('12.00')
            ->assertDontSeeText('31.00');
    }

    public function test_without_an_open_shift_the_screen_sends_the_cashier_to_open_one(): void
    {
        Livewire::actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))
            ->test(Daily::class)
            ->assertSee('لا وردية مفتوحة لك')
            ->assertDontSee('مراجعة');
    }

    public function test_whoever_manages_purchases_sees_the_daily_ones_marked(): void
    {
        $daily = $this->buy();
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $regular = $this->purchases->record(User::factory()->create()->assignRole(DefaultRole::Owner), $this->general, today()->toDateString(), [
            ['material_id' => $this->yeast->id, 'quantity' => '1', 'total' => '10'],
        ], (string) Str::uuid());

        Livewire::actingAs($accountant)->test(Index::class)
            ->assertSee('شراء يومي: سامي')
            ->set('kind', 'daily')
            ->assertSee('مشتريات '.$daily->number)
            ->assertDontSee('مشتريات '.$regular->number);

        // The cashier buys, but does not manage purchases.
        $this->actingAs($this->cashier)->get(route('purchases.index'))->assertForbidden();
        $this->actingAs($accountant)->get(route('purchases.daily'))->assertForbidden();
    }
}
