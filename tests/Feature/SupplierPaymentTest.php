<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Purchases\Show;
use App\Livewire\Shifts\Current;
use App\Models\Activity;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\ShiftService;
use App\Services\SupplierPaymentService;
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

class SupplierPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private User $cashier;

    private Shift $shift;

    private Supplier $mill;

    private SupplierPaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create(['name' => 'المحاسب'])->assignRole(DefaultRole::Accountant);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = Shift::factory()->for($this->cashier)->create();   // 200 in the drawer
        $this->mill = Supplier::factory()->create(['name' => 'مطحنة القدس']);
        $this->payments = app(SupplierPaymentService::class);
    }

    private function buy(string $total, int $daysAgo = 0, ?Supplier $supplier = null): Purchase
    {
        return app(PurchaseService::class)->record($this->accountant, $supplier ?? $this->mill, today()->subDays($daysAgo)->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => '10', 'total' => $total],
        ], (string) Str::uuid());
    }

    private function pay(string $amount, ?Purchase $purchase = null, SupplierPaymentMethod $method = SupplierPaymentMethod::OtherCash, ?Shift $shift = null, ?string $reference = null, ?string $token = null): SupplierPayment
    {
        return $this->payments->pay($this->accountant, $this->mill, $amount, $method, $token ?? (string) Str::uuid(), $purchase, $shift, $reference);
    }

    public function test_a_payment_on_one_purchase_settles_it_partly_then_fully(): void
    {
        $purchase = $this->buy('300');

        $this->pay('100', $purchase);
        $purchase->refresh();
        $this->assertSame('100.00', $purchase->paid);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $purchase->status);
        $this->assertSame('200.00', $purchase->due());

        $this->pay('٢٠٠', $purchase);
        $this->assertSame(InvoiceStatus::Paid, $purchase->fresh()->status);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::SupplierPaid->value)->latest('id')->first());
        $rows = collect($entry->changes())->keyBy('label');
        $this->assertSame('مطحنة القدس', $entry->subjectName());
        $this->assertSame('نقداً من خارج الدرج', $rows['طريقة الدفع']['new']);
        $this->assertSame("مشتريات {$purchase->number}", $rows['فواتير الشراء']['new']);
    }

    public function test_paid_to_the_supplier_it_settles_the_oldest_bills_first(): void
    {
        $newest = $this->buy('100', daysAgo: 0);
        $oldest = $this->buy('50', daysAgo: 5);
        $middle = $this->buy('80', daysAgo: 2);
        $other = $this->buy('999', supplier: Supplier::factory()->create());

        $this->pay('150');

        $this->assertSame(InvoiceStatus::Paid, $oldest->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $middle->fresh()->status);
        $this->assertSame('20.00', $newest->fresh()->paid);
        $this->assertSame('0.00', $other->fresh()->paid);
        $this->assertSame(3, SupplierPaymentAllocation::count());
        $this->assertSame('80.00', $this->payments->due($this->mill));
    }

    public function test_never_more_than_what_is_owed(): void
    {
        $purchase = $this->buy('100');
        $this->buy('50');

        $attempts = [
            'more than the bill' => fn () => $this->pay('100.01', $purchase),
            'more than the supplier is owed' => fn () => $this->pay('150.01'),
            'another supplier\'s bill' => fn () => $this->payments->pay($this->accountant, Supplier::factory()->create(), '1', SupplierPaymentMethod::OtherCash, (string) Str::uuid(), $purchase),
            'nothing' => fn () => $this->pay('0'),
            'not an amount' => fn () => $this->pay('abc'),
        ];

        foreach ($attempts as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Paid {$case}.");
            } catch (ValidationException) {
            }
        }

        $this->pay('100', $purchase);

        $this->expectException(ValidationException::class);
        $this->pay('1', $purchase);   // paid in full already
    }

    public function test_drawer_cash_lowers_the_shift_s_expected_cash(): void
    {
        $purchase = $this->buy('300');
        $shifts = app(ShiftService::class);

        $this->pay('120', $purchase, SupplierPaymentMethod::DrawerCash, $this->shift);

        $summary = $shifts->summary($this->shift->fresh());
        $this->assertSame('120.00', $summary['suppliers_paid']);
        $this->assertSame('80.00', $summary['expected']);

        // The drawer holds 80 now: no more than that comes out of it.
        try {
            $this->pay('80.01', $purchase, SupplierPaymentMethod::DrawerCash, $this->shift);
            $this->fail('Paid more than the drawer holds.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shift', $exception->errors());
        }

        // Other ways of paying leave the drawer alone.
        $this->pay('50', $purchase, SupplierPaymentMethod::Transfer, reference: 'out-٣٣');
        $this->assertSame('80.00', $shifts->expectedCash($this->shift->fresh()));
        $this->assertSame('OUT33', SupplierPayment::query()->where('method', SupplierPaymentMethod::Transfer)->sole()->reference);
    }

    public function test_drawer_cash_needs_an_open_shift_of_today(): void
    {
        $purchase = $this->buy('300');
        $closed = Shift::factory()->closed()->create();
        $leftOver = Shift::factory()->openedAt(now()->subDay())->create();

        foreach ([null, $closed, $leftOver] as $shift) {
            try {
                $this->pay('10', $purchase, SupplierPaymentMethod::DrawerCash, $shift);
                $this->fail('Paid from a drawer that may not pay.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('shift', $exception->errors());
            }
        }

        $this->expectException(ValidationException::class);
        $this->pay('10', $purchase, SupplierPaymentMethod::Transfer, reference: '  ');
    }

    public function test_the_same_request_twice_pays_once(): void
    {
        $purchase = $this->buy('300');
        $token = (string) Str::uuid();

        $first = $this->pay('100', $purchase, token: $token);
        $again = $this->pay('100', $purchase, token: $token);

        $this->assertTrue($first->is($again));
        $this->assertSame('100.00', $purchase->fresh()->paid);
    }

    public function test_only_whoever_manages_purchases_pays_suppliers(): void
    {
        $this->buy('100');

        $this->expectException(AuthorizationException::class);
        $this->payments->pay($this->cashier, $this->mill, '10', SupplierPaymentMethod::OtherCash, (string) Str::uuid());
    }

    public function test_a_payment_and_its_allocations_never_change(): void
    {
        $payment = $this->pay('50', $this->buy('100'));
        $allocation = $payment->allocations()->sole();

        $changes = [
            fn () => DB::table('supplier_payments')->where('id', $payment->id)->update(['amount' => '1']),
            fn () => DB::table('supplier_payments')->where('id', $payment->id)->delete(),
            fn () => DB::table('supplier_payment_allocations')->where('id', $allocation->id)->update(['amount' => '1']),
            fn () => DB::table('supplier_payment_allocations')->where('id', $allocation->id)->delete(),
            // Drawer cash without its shift.
            fn () => DB::table('supplier_payments')->insert(['supplier_id' => $this->mill->id, 'amount' => '5', 'method' => 'drawer_cash', 'paid_at' => now(), 'recorded_by' => $this->accountant->id]),
        ];

        foreach ($changes as $change) {
            try {
                $change();
                $this->fail('The database let a supplier payment change.');
            } catch (QueryException) {
            }
        }

        $this->assertSame('50.00', $payment->fresh()->amount);
    }

    public function test_the_purchase_page_reviews_then_pays(): void
    {
        $purchase = $this->buy('300');

        $page = Livewire::actingAs($this->accountant)->test(Show::class, ['purchase' => $purchase])
            ->call('pay')   // not even started: nothing happens
            ->call('startPaying')
            ->assertSet('payAmount', '300')
            ->assertSet('payMethod', 'other_cash')   // the accountant has no shift of their own
            ->set('payAmount', '301')
            ->call('reviewPayment')
            ->assertHasErrors('payAmount')
            ->set('payAmount', '250')
            ->set('payMethod', 'drawer_cash')
            ->set('payShiftId', (string) $this->shift->id)
            ->call('reviewPayment')
            ->assertHasErrors('payShiftId')   // the drawer holds 200
            ->set('payAmount', '120')
            ->call('reviewPayment')
            ->assertHasNoErrors()
            ->assertSee(['سيُدفع', 'درج وردية سامي', 'ويبقى عليها', '180.00']);

        $this->assertSame(0, SupplierPayment::count());

        $page->call('pay')
            ->assertSet('paying', false)
            ->assertSee(['الدفعات', '120.00', 'نقداً من درج وردية سامي', 'المتبقي للمورد', '180.00']);

        // The cashier sees it among their drawer's movements.
        Livewire::actingAs($this->cashier)->test(Current::class)
            ->assertSee(['دُفع للمورد مطحنة القدس', '120.00']);
    }

    public function test_a_paid_purchase_offers_no_payment(): void
    {
        $purchase = $this->buy('100');
        $this->pay('100', $purchase);

        Livewire::actingAs($this->accountant)->test(Show::class, ['purchase' => $purchase])
            ->assertDontSee('تسجيل دفعة')
            ->call('startPaying')
            ->assertSet('paying', false);
    }
}
