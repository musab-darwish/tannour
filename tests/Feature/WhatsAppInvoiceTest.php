<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Enums\SettingKey;
use App\Livewire\Institutions\Statement;
use App\Livewire\Invoices\Show;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\InstitutionPaymentService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SettingsService;
use App\Services\WhatsAppService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An institution's invoice sent on WhatsApp: a wa.me link with the
 * message ready, on the institution's number, from the invoice page.
 */
class WhatsAppInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppService $whatsApp;

    private User $owner;

    private User $cashier;

    private Customer $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-21 08:00', 'Asia/Gaza'));

        $this->whatsApp = app(WhatsAppService::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->school = Customer::factory()->institution()->create(['name' => 'مدرسة الشهداء', 'phone' => '0599111222']);
        TransferMethod::factory()->create(['name' => 'بنك فلسطين', 'account_holder' => 'مخبز تنّور', 'account_number' => '1234567']);
    }

    /** 100 kg at 11.00: 1100.00, due after the default 30 days. */
    private function invoice(): Invoice
    {
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-11-21 12:00', '100', '11', '', (string) Str::uuid());

        return $orders->deliver($this->cashier, $order, '100', (string) Str::uuid());
    }

    public function test_a_phone_becomes_a_whatsapp_number(): void
    {
        $this->assertSame('970599111222', $this->whatsApp->number('0599111222'));
        $this->assertSame('970599111222', $this->whatsApp->number('٠٥٩٩-١١١ ٢٢٢'));   // Arabic digits, dashes, spaces
        $this->assertSame('972501234567', $this->whatsApp->number('+972 50 123 4567'));   // written the international way: kept
        $this->assertSame('972501234567', $this->whatsApp->number('00972501234567'));
        $this->assertSame('970599111222', $this->whatsApp->number('599111222'));

        foreach (['', '0', '12345', 'غير معروف', '+0599111222', '0599111222000000000'] as $unusable) {
            $this->assertNull($this->whatsApp->number($unusable), "Accepted [{$unusable}].");
        }

        // Another country, from the settings.
        app(SettingsService::class)->save([SettingKey::WhatsappCountryCode->value => '20'] + $this->settings(), $this->owner);
        $this->assertSame('20599111222', app(WhatsAppService::class)->number('0599111222'));
    }

    public function test_the_message_says_what_is_left_by_when_and_where_to_pay(): void
    {
        $invoice = $this->invoice();
        app(PaymentService::class)->receive($this->owner, '500.00', PaymentMethod::Transfer, [$invoice->id => '500.00'], TransferMethod::query()->sole(), 'TX1000', $this->school);

        $message = $this->whatsApp->invoiceMessage($invoice->fresh());

        $this->assertSame(implode("\n", [
            'تنّور',
            'فاتورة رقم '.$invoice->number.' لـمدرسة الشهداء',
            'الإجمالي: 1,100.00 شيكل',
            'المدفوع: 500.00 شيكل',
            'المتبقي: 600.00 شيكل',
            'تستحق في: 21 ديسمبر 2026',
            'للدفع بالتحويل:',
            'بنك فلسطين: 1234567 (باسم مخبز تنّور)',
            'اكتبوا رقم الفاتورة '.$invoice->number.' في ملاحظة التحويل.',
        ]), $message);

        $link = $this->whatsApp->invoiceLink($invoice->fresh());
        $this->assertStringStartsWith('https://wa.me/970599111222?text=', $link);
        $this->assertSame($message, rawurldecode(substr($link, strlen('https://wa.me/970599111222?text='))));
    }

    public function test_a_paid_invoice_asks_for_nothing_more(): void
    {
        $invoice = $this->invoice();
        app(PaymentService::class)->receive($this->owner, '1100.00', PaymentMethod::Transfer, [$invoice->id => '1100.00'], TransferMethod::query()->sole(), 'TX1000', $this->school);

        $message = $this->whatsApp->invoiceMessage($invoice->fresh());

        $this->assertStringContainsString('المتبقي: 0.00 شيكل', $message);
        $this->assertStringNotContainsString('تستحق', $message);
        $this->assertStringNotContainsString('للدفع بالتحويل', $message);
    }

    public function test_the_invoice_page_offers_it_only_when_it_can_be_sent(): void
    {
        $invoice = $this->invoice();

        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $invoice])
            ->assertSee('إرسال على واتساب')
            ->assertSee('https://wa.me/970599111222?text=', false);

        // A phone WhatsApp cannot use: say so, instead of a link to nowhere.
        $this->school->update(['phone' => '12345']);
        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $invoice->fresh()])
            ->assertDontSee('إرسال على واتساب')
            ->assertSee('رقم جوال المؤسسة لا يصلح لواتساب');

        // A cancelled invoice is not sent.
        $this->school->update(['phone' => '0599111222']);
        app(CancellationService::class)->cancel($invoice->fresh(), $this->owner, 'كُتب الوزن خطأ');
        Livewire::actingAs($this->cashier)->test(Show::class, ['invoice' => $invoice->fresh()])->assertDontSee('إرسال على واتساب');

        // Nor by someone who does not handle institutions.
        $baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $baker->givePermissionTo('invoices.cancel');
        $this->assertFalse($baker->can('viewStatement', $this->school));
    }

    /**
     * Every setting's current value, for a save that changes one.
     *
     * @return array<string, string>
     */
    private function settings(): array
    {
        $values = [];

        foreach (SettingKey::cases() as $key) {
            if ($key !== SettingKey::BakeryLogo) {
                $values[$key->value] = app(SettingsService::class)->get($key);
            }
        }

        return $values;
    }

    // ---- A reminder of what is owed, from the statement ---------------------------

    public function test_the_statement_reminds_an_institution_of_what_it_owes(): void
    {
        $first = $this->invoice();                       // 1100.00, due 21 December
        $this->travelTo(Carbon::parse('2026-12-23 08:00', 'Asia/Gaza'));
        $orders = app(OrderService::class);
        $order = $orders->create($this->cashier, $this->school, Product::query()->sole(), '2026-12-23 12:00', '100', '11', '', (string) Str::uuid());
        $orders->deliver($this->cashier, $order, '100', (string) Str::uuid());   // 1100.00, not late yet
        app(InstitutionPaymentService::class)->receive($this->owner, $this->school, '300', PaymentMethod::Transfer, TransferMethod::query()->sole(), 'TX5501', $first->id, (string) Str::uuid());

        $message = $this->whatsApp->balanceMessage($this->school);
        $this->assertSame(implode("\n", [
            app(SettingsService::class)->get(SettingKey::BakeryName),
            'تذكير بحساب مدرسة الشهداء',
            'عليكم: 1,900.00 شيكل',
            'منها متأخر عن موعده: 800.00 شيكل',
            'للدفع بالتحويل:',
            'بنك فلسطين: 1234567 (باسم مخبز تنّور)',
            'شكراً لكم.',
        ]), $message);

        $this->actingAs($this->cashier);
        Livewire::test(Statement::class, ['customer' => $this->school])
            ->assertSee('https://wa.me/970599111222?text='.rawurlencode($message), false)
            ->assertSeeText('تذكير على واتساب')
            ->assertSeeText('(فاتورة واحدة)');
    }

    public function test_no_reminder_without_a_debt_or_a_usable_number(): void
    {
        $this->actingAs($this->cashier);
        Livewire::test(Statement::class, ['customer' => $this->school])->assertDontSeeText('تذكير على واتساب');
        $this->assertNull($this->whatsApp->balanceLink($this->school));

        $this->invoice();
        $this->school->update(['phone' => '12345']);
        $this->assertNull($this->whatsApp->balanceLink($this->school->fresh()));
        Livewire::test(Statement::class, ['customer' => $this->school])
            ->assertDontSeeText('تذكير على واتساب')
            ->assertSeeText('رقم جوال المؤسسة لا يصلح لواتساب');
    }
}
