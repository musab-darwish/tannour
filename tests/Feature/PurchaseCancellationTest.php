<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Purchases\Show;
use App\Models\Activity;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Services\SupplierPaymentService;
use App\Support\ActivityEntry;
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

class PurchaseCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Shift $shift;

    private Supplier $mill;

    private Material $yeast;

    private PurchaseService $purchases;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->shift = Shift::factory()->for(User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier))->create();
        $this->mill = Supplier::factory()->create(['name' => 'مطحنة القدس']);
        $this->yeast = app(MaterialService::class)->create($this->accountant, 'خميرة', 'kg', '0');
        $this->purchases = app(PurchaseService::class);
        $this->stock = app(StockService::class);
    }

    private function buy(): Purchase
    {
        return $this->purchases->record($this->accountant, $this->mill, today()->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => '100', 'total' => '250'],
            ['material_id' => $this->yeast->id, 'quantity' => '10', 'total' => '85'],
        ], (string) Str::uuid());
    }

    private function pay(Purchase $purchase, string $amount): void
    {
        app(SupplierPaymentService::class)->pay($this->accountant, $this->mill, $amount, SupplierPaymentMethod::OtherCash, (string) Str::uuid(), $purchase);
    }

    public function test_an_unpaid_purchase_is_cancelled_and_its_stock_goes_back_out(): void
    {
        $purchase = $this->purchases->cancel($this->accountant, $this->buy(), 'أُدخلت مرتين');

        $this->assertSame(InvoiceStatus::Cancelled, $purchase->status);
        $this->assertSame('أُدخلت مرتين', $purchase->cancelled_reason);
        $this->assertSame($this->accountant->id, $purchase->cancelled_by);
        $this->assertSame('0.000', $this->stock->balance(Material::flour()));
        $this->assertSame('0.000', $this->stock->balance($this->yeast));
        $this->assertSame(2, StockMovement::query()->where('type', StockMovementType::PurchaseCancelled)->where('direction', StockDirection::Out)->count());
        $this->assertSame(0, SupplierRefund::count());

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::PurchaseCancelled->value)->sole());
        $this->assertSame("مشتريات {$purchase->number}", $entry->subjectName());
        $this->assertSame('أُدخلت مرتين', collect($entry->changes())->keyBy('label')['السبب']['new']);
    }

    public function test_a_paid_purchase_is_cancelled_with_the_supplier_s_refund_into_a_drawer(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');
        $shifts = app(ShiftService::class);
        $before = $shifts->expectedCash($this->shift);

        $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة للمورد', SupplierPaymentMethod::DrawerCash, $this->shift);

        $refund = SupplierRefund::query()->sole();
        $this->assertSame('100.00', $refund->amount);
        $this->assertSame($this->shift->id, $refund->shift_id);
        $this->assertSame(bcadd($before, '100', 2), $shifts->expectedCash($this->shift->fresh()));
        $this->assertSame('100.00', $shifts->summary($this->shift->fresh())['suppliers_refunded']);

        // The supplier owes nothing and is owed nothing.
        $this->assertSame('0.00', app(SupplierPaymentService::class)->due($this->mill));
    }

    public function test_a_paid_purchase_needs_to_say_how_the_money_came_back(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');

        $attempts = [
            'refund_method' => fn () => $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة'),
            'refund_shift' => fn () => $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة', SupplierPaymentMethod::DrawerCash),
            'reference' => fn () => $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة', SupplierPaymentMethod::Transfer, reference: ' '),
            'reason' => fn () => $this->purchases->cancel($this->accountant, $purchase, 'خطأ', SupplierPaymentMethod::OtherCash),
        ];

        foreach ($attempts as $field => $attempt) {
            try {
                $attempt();
                $this->fail("Cancelled without {$field}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertSame(InvoiceStatus::PartiallyPaid, $purchase->fresh()->status);
        $this->assertSame('100.000', $this->stock->balance(Material::flour()));
    }

    public function test_stock_already_used_cannot_be_sent_back(): void
    {
        $purchase = $this->buy();
        $this->stock->writeOff($this->yeast, $this->accountant, '4', 'استُخدمت في العجين');

        try {
            $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة');
            $this->fail('Cancelled a purchase whose stock was used.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('خميرة', $exception->errors()['reason'][0]);
        }

        $this->assertSame(InvoiceStatus::Unpaid, $purchase->fresh()->status);
        $this->assertSame('100.000', $this->stock->balance(Material::flour()));
    }

    public function test_a_cancelled_purchase_stays_cancelled_and_takes_no_payment(): void
    {
        $purchase = $this->purchases->cancel($this->accountant, $this->buy(), 'أُدخلت مرتين');

        try {
            $this->purchases->cancel($this->accountant, $purchase, 'أُدخلت مرتين');
            $this->fail('Cancelled twice.');
        } catch (ValidationException) {
        }

        try {
            $this->pay($purchase, '1');
            $this->fail('Paid a cancelled purchase.');
        } catch (ValidationException) {
        }

        $this->expectException(QueryException::class);
        DB::table('purchases')->where('id', $purchase->id)->update(['status' => 'unpaid']);
    }

    public function test_the_database_cancels_a_paid_purchase_only_after_its_refund(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');

        $this->expectException(QueryException::class);
        DB::table('purchases')->where('id', $purchase->id)->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->accountant->id, 'cancelled_reason' => 'تجربة',
        ]);
    }

    public function test_only_whoever_manages_purchases_cancels_them(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->purchases->cancel(User::factory()->create()->assignRole(DefaultRole::Cashier), $this->buy(), 'أُدخلت مرتين');
    }

    public function test_the_statement_keeps_the_history_and_ends_even(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');
        $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة', SupplierPaymentMethod::Transfer, reference: 'in-٥');

        $rows = app(SupplierPaymentService::class)->statement($this->mill)->get()
            ->map(fn (object $row): array => [$row->kind, bcadd((string) $row->balance, '0', 2)])
            ->all();

        // Newest first: bought 335, paid 100, cancelled, 100 back.
        $this->assertSame([['refund', '0.00'], ['cancellation', '-100.00'], ['payment', '235.00'], ['purchase', '335.00']], $rows);
        $this->assertSame('IN5', SupplierRefund::query()->sole()->reference);
    }

    public function test_the_refund_and_the_cancellation_are_one_moment_however_slow_the_request(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');

        // A clock a second further on at each look: the two used to fall either side of a second.
        $moment = now()->startOfSecond();
        Carbon::setTestNow(function () use (&$moment): Carbon {
            return ($moment = $moment->copy()->addSecond())->copy();
        });

        $cancelled = $this->purchases->cancel($this->accountant, $purchase, 'رجعت البضاعة', SupplierPaymentMethod::Transfer, reference: 'IN6');
        Carbon::setTestNow();

        $this->assertTrue(SupplierRefund::query()->sole()->received_at->eq($cancelled->cancelled_at));
        $this->assertSame(['refund', 'cancellation'], app(SupplierPaymentService::class)->statement($this->mill)->limit(2)->pluck('kind')->all());
    }

    public function test_the_purchase_page_reviews_then_cancels(): void
    {
        $purchase = $this->buy();
        $this->pay($purchase, '100');

        $page = Livewire::actingAs($this->accountant)->test(Show::class, ['purchase' => $purchase])
            ->call('cancelPurchase')   // no review yet: nothing happens
            ->call('startCancelling')
            ->assertSet('refundMethod', 'other_cash')   // the accountant has no shift of their own
            ->set('cancelReason', 'خطأ')
            ->call('reviewCancel')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'رجعت البضاعة للمورد')
            ->set('refundMethod', 'drawer_cash')
            ->set('refundShiftId', (string) $this->shift->id)
            ->call('reviewCancel')
            ->assertHasNoErrors()
            ->assertSee(['ستُلغى مشتريات '.$purchase->number, 'طحين 100 كغ', 'خميرة 10 كغ', 'ويردّ المورد', 'درج وردية سامي']);

        $this->assertFalse($purchase->fresh()->isCancelled());

        $page->call('cancelPurchase')
            ->assertSet('cancelling', false)
            ->assertSee(['ملغاة', 'رجعت البضاعة للمورد', 'وردّ المورد', 'نقداً إلى درج وردية سامي'])
            ->assertDontSee('تسجيل دفعة')
            ->assertDontSee('إلغاء الفاتورة');

        $this->assertTrue($purchase->fresh()->isCancelled());
    }

    public function test_the_page_says_when_the_stock_was_used(): void
    {
        $purchase = $this->buy();
        $this->stock->writeOff($this->yeast, $this->accountant, '4', 'استُخدمت في العجين');

        Livewire::actingAs($this->accountant)->test(Show::class, ['purchase' => $purchase])
            ->call('startCancelling')
            ->set('cancelReason', 'رجعت البضاعة')
            ->call('reviewCancel')
            ->assertHasErrors('cancelReason')
            ->assertSee('استُهلك في الإنتاج');
    }
}
