<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Sales\Counter;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class SaleScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private TransferMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($this->cashier)->create();

        $bread = Product::query()->where('name', 'خبز بلدي')->firstOrFail();
        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($bread)->startingAt(now()->subDay())->create(['created_by' => $owner->id]);

        $this->bank = TransferMethod::factory()->create(['name' => 'بنك فلسطين']);
        $this->actingAs($this->cashier);
    }

    // ---- Access ------------------------------------------------------------------

    public function test_cashiers_sell_and_those_without_the_permission_cannot(): void
    {
        $this->get(route('sell'))->assertOk()->assertSee('سعر الكيلو');
        $this->get(route('home'))->assertSee(route('sell'));

        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        $this->actingAs($monitor)->get(route('sell'))->assertForbidden();
        $this->actingAs($monitor)->get(route('home'))->assertDontSee(route('sell'));
        Livewire::actingAs($monitor)->test(Counter::class)->assertForbidden();
    }

    // ---- The usual sale: a weight button, then حفظ --------------------------------------

    public function test_a_weight_button_then_save_sells_and_gets_ready_for_the_next_customer(): void
    {
        $page = Livewire::test(Counter::class);
        $firstToken = $page->get('requestToken');

        $page->call('selectWeight', '1.5')
            ->assertSet('quantity', '1.5')
            ->assertSee('9.80')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'فاتورة 1: 9.80 ₪.', type: 'success')
            ->assertSee('آخر فواتيري')
            ->assertSee('فاتورة 1')
            ->assertSet('quantity', '')
            ->assertSet('method', 'cash');

        $this->assertNotSame($firstToken, $page->get('requestToken'));

        $invoice = Invoice::query()->sole();
        $this->assertSame('9.80', $invoice->total);
        $this->assertSame('1.500', $invoice->items()->sole()->quantity);
    }

    public function test_the_cashiers_last_invoices_stay_listed_for_reprinting(): void
    {
        foreach (['1', '2', '1', '3', '1.5', '2'] as $kg) {
            Livewire::test(Counter::class)->call('selectWeight', $kg)->call('save');
        }

        // Someone else's sale is not in this cashier's list.
        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($other)->create();
        Livewire::actingAs($other)->test(Counter::class)->call('selectWeight', '1')->call('save');

        // A fresh page (as after a refresh) lists the five latest, newest first.
        $this->actingAs($this->cashier);
        Livewire::test(Counter::class)
            ->assertSeeInOrder(['فاتورة 6', 'فاتورة 5', 'فاتورة 4', 'فاتورة 3', 'فاتورة 2'])
            ->assertDontSeeHtml('فاتورة 1</span>')
            ->assertDontSeeHtml('فاتورة 7</span>')
            ->assertSee(route('invoices.print', Invoice::where('number', 2)->sole()));
    }

    public function test_only_the_configured_weights_are_accepted_from_the_buttons(): void
    {
        Livewire::test(Counter::class)
            ->call('selectWeight', '500')
            ->assertSet('quantity', '');
    }

    public function test_another_weight_can_be_typed_with_arabic_digits(): void
    {
        Livewire::test(Counter::class)
            ->set('quantity', '٢٫٧٥')
            ->assertSee('17.90')  // 2.75 × 6.50 = 17.875 → 17.88 → 17.90
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('2.750', Invoice::query()->sole()->items()->sole()->quantity);
    }

    public function test_an_invalid_weight_explains_itself_and_saves_nothing(): void
    {
        Livewire::test(Counter::class)
            ->set('quantity', 'abc')
            ->assertSee('الوزن رقم أكبر من صفر')
            ->call('save')
            ->assertHasErrors('quantity');

        $this->assertSame(0, Invoice::count());
    }

    // ---- An unusual weight -------------------------------------------------------------

    public function test_an_unusual_weight_asks_before_saving(): void
    {
        $page = Livewire::test(Counter::class)
            ->set('quantity', '30')
            ->call('save')
            ->assertSet('confirmingWeight', true)
            ->assertSee('أكبر من المعتاد');

        $this->assertSame(0, Invoice::count());

        // Changing the weight withdraws the question.
        $page->set('quantity', '3')->assertSet('confirmingWeight', false);

        $page->set('quantity', '30')->call('save')->call('confirmWeight')->assertHasNoErrors();

        $this->assertSame('30.000', Invoice::query()->sole()->items()->sole()->quantity);
    }

    public function test_saving_twice_does_not_answer_the_unusual_weight_question(): void
    {
        // Enter, then Enter again out of habit: still asking, nothing saved.
        Livewire::test(Counter::class)
            ->set('quantity', '30')
            ->call('save')
            ->call('save')
            ->assertSet('confirmingWeight', true);

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_keyboard_shortcuts_are_wired_to_the_screen(): void
    {
        $this->get(route('sell'))
            ->assertSee('x-data="saleKeys"', escape: false)
            ->assertSee('x-ref="quantity"', escape: false)
            ->assertSee('data-weight', escape: false)
            ->assertSee('اكتب الوزن مباشرة');
    }

    public function test_correcting_an_unusual_weight_saves_nothing(): void
    {
        Livewire::test(Counter::class)
            ->set('quantity', '30')
            ->call('save')
            ->call('cancelWeight')
            ->assertSet('confirmingWeight', false);

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_browser_cannot_skip_the_question_or_reuse_a_token(): void
    {
        // confirmWeight without having been asked does nothing.
        Livewire::test(Counter::class)->set('quantity', '30')->call('confirmWeight');
        $this->assertSame(0, Invoice::count());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Counter::class)->set('requestToken', 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa');
    }

    // ---- Transfers ----------------------------------------------------------------------

    public function test_a_transfer_sale_needs_the_app_and_a_number_never_used_before(): void
    {
        $page = Livewire::test(Counter::class)
            ->call('selectWeight', '2')
            ->set('method', PaymentMethod::Transfer->value)
            ->set('reference', 'TX-5001')
            ->call('save')
            ->assertHasErrors('transferMethodId');

        $token = $page->get('requestToken');

        $page->set('transferMethodId', (string) $this->bank->id)
            ->call('save')
            ->assertHasNoErrors();

        // The failed attempt kept the token; the saved sale replaced it.
        $this->assertNotSame($token, $page->get('requestToken'));

        $page->call('selectWeight', '1')
            ->set('method', PaymentMethod::Transfer->value)
            ->set('transferMethodId', (string) $this->bank->id)
            ->set('reference', 'tx 5001')
            ->call('save')
            ->assertHasErrors('reference')
            ->assertSee('استُخدم في بنك فلسطين');

        $this->assertSame(1, Invoice::count());
    }

    // ---- Without a usable shift -----------------------------------------------------------

    public function test_without_an_open_shift_only_transfers_are_possible(): void
    {
        $noShift = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($noShift)->test(Counter::class)
            ->assertSet('method', 'transfer')
            ->assertSee('لا توجد وردية مفتوحة')
            ->set('method', 'cash')
            ->call('selectWeight', '1')
            ->call('save')
            ->assertHasErrors('method');

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_shift_left_from_an_earlier_day_is_flagged(): void
    {
        Shift::query()->update(['opened_at' => now()->subDay()]);

        Livewire::test(Counter::class)
            ->assertSet('method', 'transfer')
            ->assertSee('أغلقها بعدّ النقد قبل البيع النقدي');
    }

    // ---- Without a price ------------------------------------------------------------------

    public function test_nothing_is_sold_before_a_price_is_set(): void
    {
        // The bakery's bread is archived; its new product has no price yet.
        Product::query()->update(['is_active' => false]);
        Product::factory()->create(['name' => 'كعك']);

        Livewire::test(Counter::class)
            ->assertSee('لم يُحدَّد سعر بيع كعك بعد. لا بيع قبل تحديد السعر.')
            ->call('selectWeight', '1')
            ->call('save')
            ->assertHasErrors('product');

        $this->assertSame(0, Invoice::count());
    }

    // ---- Discounts ----------------------------------------------------------------------------

    public function test_only_those_who_may_give_a_discount_see_it(): void
    {
        Livewire::test(Counter::class)->assertDontSee('مبلغ الخصم')->assertDontSeeHtml('wire:model.live="discounting"');
    }

    public function test_a_discount_shows_its_limit_and_comes_off_the_total(): void
    {
        $limited = User::factory()->create(['max_discount_percent' => '10'])->assignRole(DefaultRole::Cashier);
        $limited->givePermissionTo(Permission::GiveDiscount);
        Shift::factory()->for($limited)->create();

        Livewire::actingAs($limited)->test(Counter::class)
            ->call('selectWeight', '2')            // 13.00
            ->set('discounting', true)
            ->assertSee('حدّك 10%، أي 1.30 ₪ لهذه الفاتورة.')
            ->set('discount', '1.30')
            ->assertSee('11.70')
            ->set('discountReason', 'زبون دائم')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('discounting', false)
            ->assertSet('discount', '');

        $invoice = Invoice::query()->sole();
        $this->assertSame('1.30', $invoice->discount);
        $this->assertSame('11.70', $invoice->total);
    }

    public function test_a_discount_beyond_the_limit_or_without_a_reason_is_refused_on_the_screen(): void
    {
        $limited = User::factory()->create(['max_discount_percent' => '10'])->assignRole(DefaultRole::Cashier);
        $limited->givePermissionTo(Permission::GiveDiscount);
        Shift::factory()->for($limited)->create();

        Livewire::actingAs($limited)->test(Counter::class)
            ->call('selectWeight', '2')
            ->set('discounting', true)
            ->set('discount', '2')
            ->call('save')
            ->assertHasErrors(['discountReason'])
            ->set('discountReason', 'زبون دائم')
            ->call('save')
            ->assertHasErrors(['discount'])
            ->assertSee('أقصى خصم لك 10%')
            ->set('discount', '13')
            ->assertSee('الخصم يغطي الفاتورة كلها');

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_closed_discount_section_sends_no_discount(): void
    {
        $owner = User::query()->whereHas('roles', fn ($query) => $query->where('name', DefaultRole::Owner->value))->firstOrFail();
        Shift::factory()->for($owner)->create();

        Livewire::actingAs($owner)
            ->test(Counter::class)
            ->call('selectWeight', '2')
            ->set('discounting', true)
            ->set('discount', '1')
            ->set('discounting', false)
            ->call('save');

        $this->assertSame('0.00', Invoice::query()->sole()->discount);
    }

    // ---- The change -------------------------------------------------------------------------

    public function test_the_change_is_worked_out_for_cash(): void
    {
        Livewire::test(Counter::class)
            ->call('selectWeight', '1.5')         // 9.80
            ->call('setReceived', '20')
            ->assertSee('الباقي للزبون')
            ->assertSee('10.20')
            ->set('received', '5')
            ->assertSee('ناقص')
            ->assertSee('4.80')
            ->call('setReceived', '7')            // not a bank note: ignored
            ->assertSet('received', '5');
    }
}
