<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Suppliers\Index;
use App\Livewire\Suppliers\Show;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\SupplierPaymentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierStatementTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Supplier $mill;

    private SupplierPaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->mill = Supplier::factory()->create(['name' => 'مطحنة القدس']);
        $this->payments = app(SupplierPaymentService::class);
        $this->actingAs($this->accountant);
    }

    private function buy(string $total, int $daysAgo = 0, ?Supplier $supplier = null): Purchase
    {
        return app(PurchaseService::class)->record($this->accountant, $supplier ?? $this->mill, today()->subDays($daysAgo)->toDateString(), [
            ['material_id' => Material::flour()->id, 'quantity' => '10', 'total' => $total],
        ], (string) Str::uuid());
    }

    private function pay(string $amount, ?Purchase $purchase = null): SupplierPayment
    {
        return $this->payments->pay($this->accountant, $this->mill, $amount, SupplierPaymentMethod::OtherCash, (string) Str::uuid(), $purchase);
    }

    public function test_a_payment_plan_is_what_the_payment_then_does(): void
    {
        $older = $this->buy('100', daysAgo: 3);
        $newer = $this->buy('80', daysAgo: 1);

        $plan = $this->payments->plan($this->mill, '130');

        $this->assertSame([[$older->id, '100.00', true], [$newer->id, '30.00', false]], array_map(
            fn (array $share): array => [$share['purchase']->id, $share['amount'], $share['settles']],
            $plan,
        ));

        $this->pay('130');

        $this->assertSame(InvoiceStatus::Paid, $older->fresh()->status);
        $this->assertSame('30.00', $newer->fresh()->paid);
    }

    public function test_the_statement_runs_in_order_with_what_was_owed_after_each(): void
    {
        $first = $this->buy('100', daysAgo: 5);
        $this->travelTo(today()->subDays(3)->setTime(10, 0));
        $this->pay('60');
        $this->travelBack();
        $second = $this->buy('50', daysAgo: 1);
        $cancelledLater = $this->buy('999', daysAgo: 2);
        DB::table('purchases')->where('id', $cancelledLater->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->accountant->id, 'cancelled_reason' => 'تجربة']);
        $this->buy('7', supplier: Supplier::factory()->create());   // someone else's

        $rows = $this->payments->statement($this->mill)->get()
            ->map(fn (object $row): array => [$row->kind, (int) $row->id, bcadd((string) $row->balance, '0', 2)])
            ->all();

        // Newest first. The cancelled bill keeps its own line, and its
        // cancellation takes it back off at the moment it happened.
        $this->assertSame([
            ['cancellation', $cancelledLater->id, '90.00'],
            ['purchase', $second->id, '1089.00'],
            ['purchase', $cancelledLater->id, '1039.00'],
            ['payment', SupplierPayment::query()->sole()->id, '40.00'],
            ['purchase', $first->id, '100.00'],
        ], $rows);
        $this->assertSame('90.00', $this->payments->due($this->mill));
    }

    public function test_the_balance_is_right_on_every_page(): void
    {
        foreach (range(1, 30) as $i) {
            $this->buy('10', daysAgo: 40 - $i);
        }

        $secondPage = $this->payments->statement($this->mill)->paginate(25, page: 2);

        $this->assertSame(30, $secondPage->total());
        $this->assertSame(['50.00', '40.00', '30.00', '20.00', '10.00'], collect($secondPage->items())->map(fn (object $row): string => bcadd((string) $row->balance, '0', 2))->all());
    }

    public function test_the_statement_page_pays_the_oldest_bills_first_after_a_review(): void
    {
        $older = $this->buy('100', daysAgo: 3);
        $newer = $this->buy('80', daysAgo: 1);

        $page = Livewire::test(Show::class, ['supplier' => $this->mill])
            ->assertSee(['كشف الحساب', 'مشتريات '.$older->number, 'مشتريات '.$newer->number, '180.00'])
            ->call('startPaying')
            ->assertSet('payAmount', '180')
            ->set('payAmount', '130')
            ->call('reviewPayment')
            ->assertHasNoErrors()
            ->assertSee(['تُسدَّد بها', 'كاملة', 'جزء، ويبقى عليها 50.00']);

        $this->assertSame(0, SupplierPayment::count());

        $page->call('pay')
            ->assertSet('paying', false)
            ->assertSee(['دفعة: نقداً من خارج الدرج', '130.00', '50.00']);

        $this->assertSame(InvoiceStatus::Paid, $older->fresh()->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $newer->fresh()->status);
    }

    public function test_a_supplier_owed_nothing_offers_no_payment(): void
    {
        Livewire::test(Show::class, ['supplier' => $this->mill])
            ->assertSee('لا مشتريات ولا دفعات بعد')
            ->assertDontSee('دفعة للمورد')
            ->call('startPaying')
            ->assertSet('paying', false);
    }

    public function test_the_list_shows_what_each_supplier_is_owed(): void
    {
        $this->buy('100');
        $this->pay('30');
        Supplier::factory()->create(['name' => 'لا دين له']);

        Livewire::test(Index::class)
            ->assertSee(['مطحنة القدس', '70.00', 'لا دين له'])
            ->assertSee(route('suppliers.show', $this->mill));
    }

    public function test_the_statement_is_for_whoever_manages_purchases(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))
            ->get(route('suppliers.show', $this->mill))
            ->assertForbidden();
    }
}
