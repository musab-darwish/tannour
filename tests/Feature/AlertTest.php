<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProductionBatchStatus;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\SupplierPaymentMethod;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\AlertService;
use App\Services\SettingsService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Alerts: worked out when asked, worst first, each to whoever can put it
 * right, and gone once what caused it is.
 */
class AlertTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 18 November 2026, mid-morning.
        $this->travelTo('2026-11-18 10:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        // Enough flour: the flour minimum is not what these tests are about.
        app(StockService::class)->record(Material::flour(), StockDirection::In, '500', StockMovementType::Purchase, $this->owner);
    }

    /**
     * @return list<string>
     */
    private function keys(User $user): array
    {
        return array_column(app(AlertService::class)->for($user), 'key');
    }

    private function detail(string $key, ?User $user = null): string
    {
        $alert = collect(app(AlertService::class)->for($user ?? $this->owner))->firstWhere('key', $key);
        $this->assertNotNull($alert, "No {$key} alert.");

        return $alert['detail'];
    }

    private function setting(SettingKey $key, string $value): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $each): array => [$each->value => $settings->get($each)])->all();
        $settings->save([...$values, $key->value => $value], $this->owner);
    }

    private function shift(string $closedAt, string $difference, string $cashier): void
    {
        Shift::factory()->closed()->create([
            'user_id' => User::factory()->create(['name' => $cashier]),
            'opened_at' => '2026-11-10 06:00',
            'closed_at' => $closedAt,
            'expected_cash' => '200.00',
            'counted_cash' => bcadd('200.00', $difference, 2),
            'cash_left' => '0.00',
            'difference' => $difference,
        ]);
    }

    private function breadCount(string $day, string $actual): void
    {
        ProductCount::factory()->create([
            'work_day' => $day, 'is_opening' => false, 'opening_kg' => '10.000', 'expected_kg' => '10.000',
            'actual_kg' => $actual, 'difference_kg' => bcsub($actual, '10', 3),
        ]);
    }

    private function batch(string $producedAt, ProductionBatchStatus $status = ProductionBatchStatus::Pending): void
    {
        ProductionBatch::factory()->create([
            'produced_at' => $producedAt, 'flour_kg' => '100.000', 'bread_kg' => '100.000', 'waste_kg' => '0.000', 'status' => $status,
            ...($status === ProductionBatchStatus::Pending ? [] : ['decided_at' => $producedAt, 'decided_by' => $this->owner->id]),
        ]);
    }

    private function expense(string $amount, string $day): void
    {
        Expense::create([
            'expense_category_id' => ExpenseCategory::query()->where('name', 'إيجار')->value('id'),
            'amount' => $amount, 'spent_on' => $day, 'method' => SupplierPaymentMethod::OtherCash,
            'recorded_by' => $this->owner->id, 'request_token' => (string) Str::uuid(),
        ]);
    }

    /** Something wrong in every corner of the bakery. */
    private function aBadWeek(): void
    {
        $stock = app(StockService::class);
        $yeast = Material::factory()->create(['name' => 'خميرة', 'min_stock' => '5']);
        $stock->record($yeast, StockDirection::In, '2', StockMovementType::Purchase, $this->owner);
        $salt = Material::factory()->create(['name' => 'ملح']);
        $stock->record($salt, StockDirection::Out, '1', StockMovementType::Damage, $this->owner, mayGoBelowZero: true);

        $school = Customer::factory()->institution()->create();
        Invoice::factory()->forInstitution($school)->count(2)->create(['due_date' => '2026-11-10']);

        $this->shift('2026-11-17 14:00', '-8.00', 'سامي');

        $this->breadCount('2026-11-17', '7.000');

        $this->batch('2026-11-16 07:00');

        Payment::factory()->transfer(TransferMethod::factory()->create())->create([
            'customer_id' => $school->id, 'amount' => '300.00', 'received_at' => '2026-11-17 12:00',
            'status' => PaymentStatus::Pending, 'confirmed_at' => null, 'confirmed_by' => null,
        ]);

        FlourDeposit::factory()->active()->create(['bread_kg_remaining' => '3.000']);
        FlourDeposit::factory()->active()->create(['activated_at' => '2026-10-01 09:00']);

        Order::factory()->create(['deliver_at' => '2026-11-19 07:00', 'weight_kg' => '40.000']);

        // A kilo cost 1.00 in September and 2.00 in October.
        $this->batch('2026-09-10 07:00', ProductionBatchStatus::Verified);
        $this->expense('100.00', '2026-09-10');
        $this->batch('2026-10-10 07:00', ProductionBatchStatus::Verified);
        $this->expense('200.00', '2026-10-10');
    }

    public function test_the_owner_sees_every_alert_the_worst_first(): void
    {
        $this->aBadWeek();

        $this->assertSame([
            'negative_stock', 'low_stock', 'overdue_invoices', 'shift_shortage', 'bread_count',
            'pending_batches', 'pending_transfers', 'deposits_low', 'cost_rise',
            'deposits_stale', 'orders_tomorrow',
        ], $this->keys($this->owner));

        $this->assertStringStartsWith('ملح.', $this->detail('negative_stock'));
        $this->assertSame('خميرة', $this->detail('low_stock'));
        $this->assertSame('فاتورتان لمؤسسة واحدة، 24.00 ₪', $this->detail('overdue_invoices'));
        $this->assertSame('وردية واحدة أمس واليوم بعجز 8.00 ₪ في وردية سامي', $this->detail('shift_shortage'));
        $this->assertStringStartsWith('مطابقة واحدة أمس واليوم', $this->detail('bread_count'));
        $this->assertSame('دفعة واحدة من أيام سابقة، منذ يومين', $this->detail('pending_batches'));
        $this->assertSame('تحويل واحد بـ 300.00 ₪، منذ أمس', $this->detail('pending_transfers'));
        $this->assertStringStartsWith('إيصال واحد بقي فيه أقل من', $this->detail('deposits_low'));
        $this->assertStringContainsString('بزيادة', $this->detail('cost_rise'));
        $this->assertStringContainsString('100', $this->detail('cost_rise'));
        $this->assertStringStartsWith('إيصال واحد لم يُسحب منه خبز منذ 30 يوماً', $this->detail('deposits_stale'));
        $this->assertStringStartsWith('طلب واحد بـ', $this->detail('orders_tomorrow'));
    }

    public function test_each_alert_goes_only_to_who_can_put_it_right(): void
    {
        $this->aBadWeek();
        $role = fn (DefaultRole $role): User => User::factory()->create()->assignRole($role);

        // The cashier buys daily needs, takes in customers' flour and invoices institutions.
        $this->assertSame(['negative_stock', 'low_stock', 'deposits_low', 'deposits_stale', 'orders_tomorrow'], $this->keys($role(DefaultRole::Cashier)));
        $this->assertSame(['negative_stock', 'low_stock', 'pending_transfers'], $this->keys($role(DefaultRole::Accountant)));
        $this->assertSame(['pending_batches', 'deposits_low', 'deposits_stale'], $this->keys($role(DefaultRole::Monitor)));
        $this->assertSame(['orders_tomorrow'], $this->keys($role(DefaultRole::ProductionManager)));
    }

    public function test_a_bakery_in_order_has_no_alerts_and_what_is_normal_does_not_alert(): void
    {
        // Today's batch waits for the monitor as it should; a shift closed
        // three days ago is old news; a shortage under the threshold is change.
        $this->batch('2026-11-18 06:00');
        $this->shift('2026-11-15 14:00', '-50.00', 'رنا');
        $this->shift('2026-11-18 09:00', '-2.00', 'سامي');
        $this->breadCount('2026-11-18', '9.000');
        FlourDeposit::factory()->active()->create();

        $this->assertSame([], $this->keys($this->owner));

        // Zero: every shortage alerts.
        $this->setting(SettingKey::ShiftShortageAlert, '0');
        $this->assertSame(['shift_shortage'], $this->keys($this->owner));
    }

    public function test_the_cost_alert_needs_a_rise_above_the_setting_and_two_whole_months(): void
    {
        $this->batch('2026-10-10 07:00', ProductionBatchStatus::Verified);
        $this->expense('200.00', '2026-10-10');

        // No September to compare with.
        $this->assertSame([], $this->keys($this->owner));

        $this->batch('2026-09-10 07:00', ProductionBatchStatus::Verified);
        $this->expense('190.00', '2026-09-10');
        // The months are kept until the next working day; a September
        // recorded late shows from tomorrow.
        $this->assertSame([], $this->keys($this->owner));
        $this->travelTo('2026-11-19 04:00');

        // 1.90 to 2.00 is a rise of 5.3%: above the default 5.
        $this->assertSame(['cost_rise'], $this->keys($this->owner));

        $this->setting(SettingKey::CostRiseAlertPercent, '6');
        $this->assertSame([], $this->keys($this->owner));
    }

    public function test_the_home_page_lists_the_users_alerts_with_their_links(): void
    {
        $this->actingAs($this->owner)->get(route('home'))->assertOk()->assertSee('لا تنبيهات الآن.');

        $this->aBadWeek();

        $this->actingAs($this->owner)->get(route('home'))
            ->assertOk()
            ->assertSeeInOrder(['تنبيهات', 'رصيد مخزون تحت الصفر', 'فواتير مؤسسات متأخرة', 'تحويلات بانتظار التأكيد', 'طلبات مؤسسات موعدها غداً'])
            ->assertSee('فاتورتان لمؤسسة واحدة، 24.00 ₪')
            ->assertSee('href="'.route('transfers.pending').'"', escape: false)
            ->assertSee('href="'.route('reports.debts').'"', escape: false);

        // The production manager sees only what is theirs.
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))->get(route('home'))
            ->assertSee('طلبات مؤسسات موعدها غداً')
            ->assertDontSee('فواتير مؤسسات متأخرة');
    }

    public function test_an_overdue_invoice_paid_stops_alerting(): void
    {
        $invoice = Invoice::factory()->forInstitution()->create(['due_date' => '2026-11-10']);
        $this->assertSame(['overdue_invoices'], $this->keys($this->owner));

        $invoice->update(['status' => InvoiceStatus::Paid, 'paid' => $invoice->total]);
        $this->assertSame([], $this->keys($this->owner));
    }
}
