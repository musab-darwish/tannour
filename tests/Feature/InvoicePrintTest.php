<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SettingKey;
use App\Livewire\Sales\Counter;
use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\SaleService;
use App\Services\SettingsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoicePrintTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();

        $bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);

        $this->actingAs($this->cashier);
    }

    private function sale(string $quantity = '1.5', PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null): Invoice
    {
        return app(SaleService::class)->sellDirect(
            $this->cashier,
            (string) Str::uuid(),
            $quantity,
            $method,
            $method === PaymentMethod::Transfer ? TransferMethod::factory()->create(['name' => 'بنك فلسطين']) : null,
            $reference,
        );
    }

    // ---- What is printed --------------------------------------------------------------

    public function test_the_receipt_shows_what_the_spec_asks_for_in_shekels(): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();
        $settings->save([...$values, 'bakery_name' => 'مخبز السلام', 'bakery_phone' => '0599000000'], $this->owner);

        $invoice = $this->sale('1.5', PaymentMethod::Transfer, 'tx-5001');

        $this->get(route('invoices.print', $invoice))
            ->assertOk()
            ->assertSeeInOrder([
                'مخبز السلام', '0599000000',
                'فاتورة رقم', (string) $invoice->number,
                'الكاشير', 'سامي',
                'خبز بلدي', '1.5', 'كغ', '6.50', '9.75 شيكل',
                'المجموع', '9.75 شيكل',
                'التقريب', '0.05',
                'الإجمالي', '9.80 شيكل',
                'تحويل — بنك فلسطين', 'TX5001',
            ])
            ->assertDontSee('₪')
            ->assertDontSee('نسخة')
            ->assertSee('window.print()', escape: false);
    }

    public function test_a_round_total_has_no_rounding_line(): void
    {
        $this->get(route('invoices.print', $this->sale('2')))   // 13.00 exactly
            ->assertSee('13.00 شيكل')
            ->assertDontSee('التقريب');
    }

    // ---- Original and copies --------------------------------------------------------------

    public function test_the_first_print_is_the_original_and_every_later_one_a_logged_copy(): void
    {
        $invoice = $this->sale();

        $this->get(route('invoices.print', $invoice))->assertDontSee('نسخة');
        $this->get(route('invoices.print', $invoice))->assertSee('نسخة رقم 1، وليست فاتورة جديدة');
        $this->get(route('invoices.print', $invoice))->assertSee('نسخة رقم 2');

        $this->assertSame(3, $invoice->fresh()->printed_count);
        $this->assertSame(2, Activity::where('description', ActivityDescription::InvoiceReprinted->value)->count());
    }

    public function test_a_cancelled_invoice_prints_only_as_a_marked_copy(): void
    {
        $invoice = $this->sale();
        $this->get(route('invoices.print', $invoice));
        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'خطأ']);

        $this->get(route('invoices.print', $invoice))
            ->assertOk()
            ->assertSee('ملغاة')
            ->assertSee('نسخة رقم 1');

        $this->assertSame(1, $invoice->fresh()->printed_count);
    }

    // ---- Who may print -----------------------------------------------------------------------

    public function test_the_cashier_who_sold_and_the_owner_may_print_but_not_another_cashier(): void
    {
        $invoice = $this->sale();

        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->actingAs($other)->get(route('invoices.print', $invoice))->assertForbidden();

        $this->actingAs($this->owner)->get(route('invoices.print', $invoice))->assertOk();

        // The cashier who lost the right to sell no longer prints either.
        Role::findByName(DefaultRole::Cashier->value)->revokePermissionTo(Permission::CreateSales->value);
        $this->actingAs($this->cashier->fresh())->get(route('invoices.print', $invoice))->assertForbidden();

        auth()->logout();
        $this->get(route('invoices.print', $invoice))->assertRedirect(route('login'));
    }

    public function test_the_receipt_can_be_framed_by_this_site_only(): void
    {
        $this->get(route('invoices.print', $this->sale()))
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'")
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    // ---- From the sale screen -----------------------------------------------------------------

    public function test_the_sale_screen_prints_each_sale_and_offers_a_reprint(): void
    {
        $page = Livewire::test(Counter::class)
            ->call('selectWeight', '1')
            ->call('save');

        $invoice = Invoice::query()->sole();

        $page->assertDispatched('print-invoice', url: route('invoices.print', $invoice))
            ->assertSee('إعادة الطباعة (نسخة)')
            ->assertSee(route('invoices.print', $invoice));
    }
}
