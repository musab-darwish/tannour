<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\Invoices\Index;
use App\Livewire\Invoices\Show;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\SaleService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceListTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $colleague;

    private TransferMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->colleague = User::factory()->create(['name' => 'رامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();
        Shift::factory()->for($this->colleague)->create();

        $bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($bread)->startingAt(now()->subDays(10))->create(['created_by' => $this->owner->id]);

        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->actingAs($this->cashier);
    }

    private function sell(User $cashier, string $kg, ?string $reference = null): Invoice
    {
        return app(SaleService::class)->sellDirect(
            $cashier,
            (string) Str::uuid(),
            $kg,
            $reference !== null ? PaymentMethod::Transfer : PaymentMethod::Cash,
            $reference !== null ? $this->bank : null,
            $reference,
        );
    }

    // ---- Who sees what -----------------------------------------------------------------

    public function test_a_cashier_sees_only_their_own_invoices(): void
    {
        $mine = $this->sell($this->cashier, '1');
        $theirs = $this->sell($this->colleague, '2');

        Livewire::test(Index::class)
            ->assertSee(route('invoices.show', $mine))
            ->assertDontSee(route('invoices.show', $theirs))
            ->assertDontSee('الكاشير')
            ->assertSeeText('فاتورة واحدة،');

        $this->get(route('invoices.show', $mine))->assertOk();
        $this->get(route('invoices.show', $theirs))->assertForbidden();
        $this->get(route('home'))->assertSee(route('invoices.index'));
    }

    public function test_whoever_sees_reports_sees_everyones_and_filters_by_cashier(): void
    {
        $mine = $this->sell($this->cashier, '1');
        $theirs = $this->sell($this->colleague, '2');

        Livewire::actingAs($this->owner)->test(Index::class)
            ->assertSee(route('invoices.show', $mine))
            ->assertSee(route('invoices.show', $theirs))
            ->set('cashier', (string) $this->colleague->id)
            ->assertDontSee(route('invoices.show', $mine))
            ->assertSee(route('invoices.show', $theirs));

        $this->actingAs($this->owner)->get(route('invoices.show', $theirs))->assertOk();
    }

    public function test_a_cashier_cannot_filter_their_way_into_others_invoices(): void
    {
        $theirs = $this->sell($this->colleague, '2');

        Livewire::test(Index::class)
            ->set('cashier', (string) $this->colleague->id)
            ->assertDontSee(route('invoices.show', $theirs));
    }

    public function test_those_who_neither_sell_nor_see_reports_have_no_invoices_screen(): void
    {
        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        $this->actingAs($monitor)->get(route('invoices.index'))->assertForbidden();
        $this->actingAs($monitor)->get(route('home'))->assertDontSee(route('invoices.index'));
        Livewire::actingAs($monitor)->test(Index::class)->assertForbidden();
    }

    // ---- Finding an invoice -------------------------------------------------------------------

    public function test_search_finds_by_invoice_number_or_any_way_of_writing_a_transfer_number(): void
    {
        $first = $this->sell($this->cashier, '1');
        $second = $this->sell($this->cashier, '2', 'TX-5001');

        Livewire::test(Index::class)
            ->set('search', (string) $first->number)
            ->assertSee(route('invoices.show', $first))
            ->assertDontSee(route('invoices.show', $second))
            ->set('search', 'tx 5001')
            ->assertSee(route('invoices.show', $second))
            ->assertDontSee(route('invoices.show', $first))
            ->set('search', '--')
            ->assertSee('لا نتائج');
    }

    public function test_a_search_looks_at_every_day_but_the_day_filter_narrows_the_list(): void
    {
        $this->travelTo(now()->subDays(3));
        $old = $this->sell($this->cashier, '1');
        $this->travelBack();
        $today = $this->sell($this->cashier, '2');

        Livewire::test(Index::class)
            ->set('day', today()->toDateString())
            ->assertSee(route('invoices.show', $today))
            ->assertDontSee(route('invoices.show', $old))
            ->set('search', (string) $old->number)
            ->assertSee(route('invoices.show', $old));
    }

    public function test_status_and_shift_filters(): void
    {
        $kept = $this->sell($this->cashier, '1');
        $cancelled = $this->sell($this->cashier, '2');
        $cancelled->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'خطأ']);

        Livewire::test(Index::class)
            ->set('status', 'cancelled')
            ->assertSee(route('invoices.show', $cancelled))
            ->assertDontSee(route('invoices.show', $kept));

        $otherShift = $this->sell($this->colleague, '3');

        Livewire::actingAs($this->owner)->withQueryParams(['shift' => (string) $kept->shift_id])->test(Index::class)
            ->assertSee('وردية #'.$kept->shift_id)
            ->assertSee(route('invoices.show', $kept))
            ->assertDontSee(route('invoices.show', $otherShift))
            ->call('clearShift')
            ->assertSee(route('invoices.show', $otherShift));
    }

    public function test_the_totals_leave_out_cancelled_invoices(): void
    {
        $this->sell($this->cashier, '1');   // 6.50
        $this->sell($this->cashier, '2');   // 13.00
        $this->sell($this->cashier, '3')->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'خطأ']);

        Livewire::test(Index::class)->assertSeeInOrder(['2', 'فاتورة', '19.50']);
    }

    public function test_tampered_filters_in_the_address_bar_are_ignored(): void
    {
        $invoice = $this->sell($this->cashier, '1');

        $this->get(route('invoices.index', ['day' => '2026-02-31', 'status' => "' OR 1=1", 'shift' => 'x', 'cashier' => '-1', 'type' => 'nonsense']))
            ->assertOk()
            ->assertSee(route('invoices.show', $invoice));
    }

    public function test_long_lists_are_split_into_pages(): void
    {
        Invoice::factory()->count(Index::PER_PAGE + 1)->create(['issued_by' => $this->cashier->id]);

        Livewire::test(Index::class)->assertSee('صفحة 1 من 2');
    }

    // ---- The details page -------------------------------------------------------------------------

    public function test_the_details_show_lines_amounts_payments_and_prints(): void
    {
        $invoice = $this->sell($this->cashier, '1.5', 'TX-5001');

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->assertSee('فاتورة '.$invoice->number)
            ->assertSee('زبون عابر')
            ->assertSeeInOrder(['خبز بلدي', '1.5', 'كغ', '6.50', '9.75'])
            ->assertSeeInOrder(['المجموع', '9.75', 'التقريب', '0.05', 'الإجمالي', '9.80', 'المدفوع', '9.80'])
            ->assertSee('TX5001')
            ->assertSee('لم تُطبع')
            ->assertSee(route('invoices.print', $invoice));
    }

    public function test_a_cancelled_invoice_says_who_cancelled_it_and_why(): void
    {
        $invoice = $this->sell($this->cashier, '1');
        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'وزن خاطئ']);

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->assertSee('ملغاة')
            ->assertSee('أبو خالد')
            ->assertSee('وزن خاطئ');
    }
}
