<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Livewire\Customers\Index as CustomersIndex;
use App\Livewire\Institutions\Statement;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InstitutionStatementService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An institution's statement: every invoice, payment and refund in order,
 * the balance after each, and a period with the balance brought forward.
 */
class InstitutionStatementTest extends TestCase
{
    use RefreshDatabase;

    private InstitutionStatementService $statements;

    private PaymentService $payments;

    private User $owner;

    private User $cashier;

    private Customer $school;

    private TransferMethod $bank;

    private Invoice $first;

    private Invoice $cancelled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-01 08:00', 'Asia/Gaza'));

        $this->statements = app(InstitutionStatementService::class);
        $this->payments = app(PaymentService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء']);
        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين', 'account_number' => '1234567']);

        $this->history();
    }

    /** An invoice for $kilos × 11.00, delivered now. */
    private function deliver(string $kilos): Invoice
    {
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->school, Product::query()->sole(), now()->format('Y-m-d H:i'), $kilos, '11', '', (string) Str::uuid());

        return $orders->deliver($this->cashier, $order, $kilos, (string) Str::uuid());
    }

    /**
     * 1 Nov: invoice 220. 2 Nov: 1000 by transfer (220 settles it, 780 credit).
     * 3 Nov: invoice 330, paid from credit, then cancelled: its money back as
     * credit. 4 Nov: a transfer of 100 waiting, and one of 50 rejected.
     * 5 Nov: 200 of the credit given back in cash.
     */
    private function history(): void
    {
        $this->first = $this->deliver('20');

        $this->travelTo(Carbon::parse('2026-11-02 09:00', 'Asia/Gaza'));
        $this->payments->receive($this->owner, '1000.00', PaymentMethod::Transfer, [$this->first->id => '220.00'], $this->bank, 'TX1000', $this->school);

        $this->travelTo(Carbon::parse('2026-11-03 09:00', 'Asia/Gaza'));
        $this->cancelled = $this->deliver('30');
        app(CancellationService::class)->cancel($this->cancelled, $this->owner, 'كُتب الوزن خطأ');

        $this->travelTo(Carbon::parse('2026-11-04 09:00', 'Asia/Gaza'));
        $this->payments->receive($this->cashier, '100.00', PaymentMethod::Transfer, [], $this->bank, 'TX2000', $this->school, confirmed: false);
        $never = $this->payments->receive($this->cashier, '50.00', PaymentMethod::Transfer, [], $this->bank, 'TX3000', $this->school, confirmed: false);
        $this->payments->reject($never, $this->owner, 'لا يوجد تحويل بهذا الرقم');

        $this->travelTo(Carbon::parse('2026-11-05 09:00', 'Asia/Gaza'));
        $drawer = Shift::factory()->for($this->owner)->create();
        $this->payments->refundCredit($this->owner, $this->school, '200', PaymentMethod::Cash, $drawer, null, null, 'طلبت المدرسة جزءاً من رصيدها', (string) Str::uuid());
    }

    public function test_the_balance_follows_the_money_line_by_line(): void
    {
        $period = $this->statements->period('2026-11-01', '2026-11-05');
        $statement = $this->statements->statement($this->school, $period['from'], $period['to']);

        $this->assertSame('0.00', $statement['opening']);
        $this->assertSame(
            [
                ['invoice', '220.00', '0.00', true, '220.00'],
                ['payment', '0.00', '1000.00', true, '-780.00'],
                ['invoice', '330.00', '0.00', false, '-780.00'],   // cancelled: listed, charges nothing
                ['payment', '0.00', '100.00', false, '-780.00'],   // waiting: listed, counts nothing
                ['refund', '200.00', '0.00', true, '-580.00'],
            ],
            $statement['entries']->map(fn (array $entry): array => [$entry['kind'], $entry['charge'], $entry['paid'], $entry['counted'], $entry['balance']])->all(),
        );

        // The rejected transfer is not listed, and the closing balance is what it owes less its credit.
        $this->assertFalse($statement['entries']->contains(fn (array $entry): bool => $entry['payment']?->reference === 'TX3000'));
        $this->assertSame('-580.00', $statement['closing']);
        $this->assertSame('580.00', $this->payments->credit($this->school)['available']);
        $this->assertSame('0.00', app(OrderService::class)->institutionDebt($this->school)['owed']);
        $this->assertSame('100.00', $this->statements->waiting($this->school));
    }

    public function test_a_period_starts_from_the_balance_brought_forward(): void
    {
        $period = $this->statements->period('2026-11-03', '2026-11-04');
        $statement = $this->statements->statement($this->school, $period['from'], $period['to']);

        $this->assertSame('-780.00', $statement['opening']);   // 220 charged, 1000 paid before 3 Nov
        $this->assertSame(['invoice', 'payment'], $statement['entries']->pluck('kind')->all());
        $this->assertSame('-780.00', $statement['closing']);
    }

    public function test_the_period_is_read_safely(): void
    {
        $default = $this->statements->period('not a date', '2026-02-30');   // rolls over: refused
        $this->assertSame(['2026-08-06', '2026-11-05'], [$default['from']->format('Y-m-d'), $default['to']->format('Y-m-d')]);

        $reversed = $this->statements->period('2026-11-05', '٢٠٢٦-١١-٠١');   // Arabic digits, and backwards
        $this->assertSame(['2026-11-01 00:00:00', '2026-11-05 23:59:59'], [$reversed['from']->format('Y-m-d H:i:s'), $reversed['to']->format('Y-m-d H:i:s')]);
        $this->assertSame('Asia/Gaza', $reversed['from']->getTimezone()->getName());
        $this->assertInstanceOf(CarbonImmutable::class, $reversed['to']);
    }

    public function test_the_statement_page_shows_where_it_stands_and_each_line(): void
    {
        Livewire::actingAs($this->cashier)->withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-05'])
            ->test(Statement::class, ['customer' => $this->school])
            ->assertSee('الرصيد المنقول')
            ->assertSee('ملغاة، لا تُحسب')
            ->assertSee('بانتظار التأكيد، لا تُحسب')
            ->assertSee('طلبت المدرسة جزءاً من رصيدها')
            ->assertSee('580.00')
            ->assertDontSee('TX3000')
            ->set('from', '2026-11-03')
            ->assertSee('780.00')
            ->assertSet('to', '2026-11-05');
    }

    public function test_the_statement_is_for_the_cashier_and_the_accountant_and_only_for_institutions(): void
    {
        $this->actingAs($this->cashier)->get(route('institutions.statement', $this->school))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Accountant))->get(route('institutions.statement', $this->school))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager))->get(route('institutions.statement', $this->school))->assertForbidden();

        // Even the owner, who passes every check, gets no statement for an individual.
        $person = Customer::factory()->create();
        $this->actingAs($this->owner)->get(route('institutions.statement', $person))->assertNotFound();
        $this->actingAs($this->owner)->get(route('institutions.statement.print', $person))->assertNotFound();
    }

    public function test_the_printed_statement_has_the_bakery_the_lines_and_where_to_pay(): void
    {
        $this->actingAs($this->cashier)
            ->get(route('institutions.statement.print', ['customer' => $this->school, 'from' => '2026-11-01', 'to' => '2026-11-05']))
            ->assertOk()
            ->assertSee('كشف حساب: مدرسة الشهداء')
            ->assertSee('لها 580.00 شيكل')
            ->assertSee('(ملغاة، لا تُحسب)')
            ->assertSee('للدفع بالتحويل')
            ->assertSee('1234567')
            ->assertDontSee('TX3000');
    }

    public function test_the_customers_list_and_the_invoice_lead_to_the_statement(): void
    {
        Livewire::actingAs($this->cashier)->test(CustomersIndex::class)->assertSee(route('institutions.statement', $this->school));

        $this->actingAs($this->cashier)->get(route('invoices.show', $this->first))->assertSee(route('institutions.statement', $this->school));
    }
}
