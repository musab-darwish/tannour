<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Flour\Show;
use App\Livewire\Invoices\Show as InvoiceShow;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Material;
use App\Models\Price;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\FlourService;
use App\Services\StockService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FlourDepositCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Shift $shift;

    private FlourService $flour;

    private CancellationService $cancellations;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = Shift::factory()->for($this->cashier)->create();
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $this->owner->id]);

        $this->flour = app(FlourService::class);
        $this->cancellations = app(CancellationService::class);
        $this->stock = app(StockService::class);
    }

    private function received(string $kg = '25'): FlourDeposit
    {
        return $this->flour->receive($this->cashier, Customer::factory()->create(['name' => 'أم محمد']), $kg, FlourPricingMode::PerKilogram);
    }

    /** Received, accepted and paid in cash: 25 kg of flour in the store, 50 shekels in the drawer. */
    private function paid(string $kg = '25'): FlourDeposit
    {
        $deposit = $this->received($kg);
        $this->flour->inspect($deposit, $this->owner, true);

        return $this->flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);
    }

    private function flourInStore(): string
    {
        return $this->stock->balance(Material::flour());
    }

    public function test_an_unpaid_deposit_is_cancelled_with_its_reason(): void
    {
        $waiting = $this->received();
        $accepted = $this->received('10');
        $this->flour->inspect($accepted, $this->owner, true);

        $this->flour->cancel($waiting, $this->cashier, 'كُتب الوزن خطأ');
        $this->flour->cancel($accepted, $this->cashier, 'رحل الزبون ولم يدفع');

        foreach ([$waiting, $accepted] as $deposit) {
            $deposit->refresh();
            $this->assertSame(FlourDepositStatus::Cancelled, $deposit->status);
            $this->assertSame($this->cashier->id, $deposit->cancelled_by);
            $this->assertNotNull($deposit->cancelled_at);
        }

        // Nothing was paid and nothing entered the store.
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(2, Activity::where('description', ActivityDescription::FlourDepositCancelled->value)->count());
    }

    public function test_cancelling_an_unpaid_deposit_needs_a_reason_and_the_flour_service(): void
    {
        $deposit = $this->received();

        try {
            $this->flour->cancel($deposit, $this->cashier, 'خطأ');
            $this->fail('A reason under 5 letters was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        try {
            $this->flour->cancel($deposit, User::factory()->create()->assignRole(DefaultRole::ProductionManager), 'كُتب الوزن خطأ');
            $this->fail('Someone outside the flour service cancelled a deposit.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(FlourDepositStatus::Pending, $deposit->fresh()->status);
    }

    public function test_a_finished_or_paid_deposit_is_not_cancelled_as_unpaid(): void
    {
        $rejected = $this->received();
        $this->flour->inspect($rejected, $this->owner, false, 'مسوس');
        $paid = $this->paid();

        foreach ([$rejected, $paid] as $deposit) {
            try {
                $this->flour->cancel($deposit, $this->cashier, 'رحل الزبون');
                $this->fail('A rejected or paid deposit was cancelled without its invoice.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame(FlourDepositStatus::Rejected, $rejected->fresh()->status);
        $this->assertSame(FlourDepositStatus::Active, $paid->fresh()->status);
    }

    public function test_cancelling_the_fee_invoice_gives_back_the_fee_and_the_flour(): void
    {
        $deposit = $this->paid();
        $this->assertSame('25.000', $this->flourInStore());

        $invoice = $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);

        $this->assertSame(InvoiceStatus::Cancelled, $invoice->status);
        $this->assertSame('50.00', $invoice->payments()->where('kind', PaymentKind::Refund)->sole()->amount);

        $deposit->refresh();
        $this->assertSame(FlourDepositStatus::Cancelled, $deposit->status);
        $this->assertSame('غيّر الزبون رأيه', $deposit->cancelled_reason);
        $this->assertSame($this->owner->id, $deposit->cancelled_by);

        // The flour leaves the store, back to the customer.
        $return = StockMovement::query()->where('type', StockMovementType::FlourDepositReturn)->sole();
        $this->assertSame(StockDirection::Out, $return->direction);
        $this->assertSame('25.000', $return->quantity);
        $this->assertTrue($return->source->is($deposit));
        $this->assertSame('0.000', $this->flourInStore());

        $this->assertSame(1, Activity::where('description', ActivityDescription::InvoiceCancelled->value)->count());
        $this->assertSame(1, Activity::where('description', ActivityDescription::FlourDepositCancelled->value)->count());
    }

    public function test_the_reprinted_receipt_of_a_cancelled_deposit_owes_no_bread(): void
    {
        $deposit = $this->paid();
        $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);

        $this->actingAs($this->cashier)->get(route('invoices.print', $deposit->invoice_id))
            ->assertOk()
            ->assertSee('ملغاة')
            ->assertSee('الإيصال ملغى: رُدّت الأجرة وأُعيد الطحين، ولا رصيد خبز له.')
            ->assertDontSee('المتبقي عند الطباعة');
    }

    public function test_a_deposit_bread_was_taken_from_keeps_its_invoice(): void
    {
        $deposit = $this->paid();
        $this->flour->withdraw($deposit, $this->cashier, '1', (string) Str::uuid());

        try {
            $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);
            $this->fail('The invoice of a deposit bread was taken from was cancelled.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('سُحب خبز', $exception->errors()['reason'][0]);
        }

        // Nothing moved: no refund, no flour out, the balance still open.
        $this->assertSame(InvoiceStatus::Paid, $deposit->invoice->fresh()->status);
        $this->assertSame(0, $deposit->invoice->payments()->where('kind', PaymentKind::Refund)->count());
        $this->assertSame('25.000', $this->flourInStore());
        $this->assertSame(FlourDepositStatus::Active, $deposit->fresh()->status);
    }

    public function test_a_withdrawal_corrected_back_in_full_counts_as_nothing_taken(): void
    {
        $deposit = $this->paid();
        $wrong = $this->flour->withdraw($deposit, $this->cashier, '5', (string) Str::uuid());
        $this->flour->correctWithdrawal($wrong, $this->owner, '5', 'سُجّل على الإيصال الخطأ');

        $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);

        $this->assertSame(FlourDepositStatus::Cancelled, $deposit->fresh()->status);
    }

    public function test_flour_the_store_no_longer_holds_cannot_be_given_back(): void
    {
        $deposit = $this->paid();
        // The store went down by other means (phase 4 will add production and waste).
        $this->stock->record(Material::flour(), StockDirection::Out, '20', StockMovementType::FlourDepositReturn, $this->owner);

        try {
            $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);
            $this->fail('More flour was given back than the store holds.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('لا يكفي', $exception->errors()['reason'][0]);
        }

        $this->assertSame(InvoiceStatus::Paid, $deposit->invoice->fresh()->status);
        $this->assertSame(FlourDepositStatus::Active, $deposit->fresh()->status);
    }

    public function test_a_cancelled_deposit_hands_out_nothing_and_stays_cancelled(): void
    {
        $deposit = $this->paid();
        $wrong = $this->flour->withdraw($deposit, $this->cashier, '5', (string) Str::uuid());
        $this->flour->correctWithdrawal($wrong, $this->owner, '5', 'سُجّل على الإيصال الخطأ');
        $this->cancellations->cancel($deposit->invoice, $this->owner, 'غيّر الزبون رأيه', PaymentMethod::Cash, $this->shift);

        try {
            $this->flour->withdraw($deposit, $this->cashier, '1', (string) Str::uuid());
            $this->fail('Bread was drawn from a cancelled deposit.');
        } catch (ValidationException) {
        }

        $this->expectException(QueryException::class);
        DB::table('flour_deposits')->where('id', $deposit->id)->update(['status' => 'active']);
    }

    public function test_the_database_cancels_a_paid_deposit_only_with_its_invoice_and_untouched(): void
    {
        $deposit = $this->paid();

        // Its invoice still stands.
        try {
            DB::table('flour_deposits')->where('id', $deposit->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_reason' => 'تجربة']);
            $this->fail('A paid deposit was cancelled while its invoice stood.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('cancelled only untouched', $exception->getMessage());
        }

        // Bread was taken from it.
        $other = $this->paid('10');
        $this->flour->withdraw($other, $this->cashier, '2', (string) Str::uuid());
        DB::table('invoices')->where('id', $other->invoice_id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancelled_reason' => 'تجربة']);

        $this->expectException(QueryException::class);
        DB::table('flour_deposits')->where('id', $other->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_reason' => 'تجربة']);
    }

    public function test_the_deposit_page_cancels_an_unpaid_deposit(): void
    {
        $deposit = $this->received();

        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $deposit])
            ->assertSee('إلغاء الإيصال')
            ->set('cancelling', true)
            ->set('cancelReason', 'خطأ')
            ->call('cancelDeposit')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'كُتب الوزن خطأ')
            ->call('cancelDeposit')
            ->assertHasNoErrors()
            ->assertSee('ألغاه سامي')
            ->assertSee('كُتب الوزن خطأ')
            ->assertDontSeeHtml('wire:click="$set(\'cancelling\', true)"');

        $this->assertSame(FlourDepositStatus::Cancelled, $deposit->fresh()->status);
    }

    public function test_the_deposit_page_sends_a_paid_one_to_its_invoice(): void
    {
        $deposit = $this->paid();
        $points = 'لإلغائه ألغِ فاتورة أجرته';

        // Only whoever may cancel invoices is shown the way.
        Livewire::actingAs($this->cashier)->test(Show::class, ['deposit' => $deposit])->assertDontSee($points);
        Livewire::actingAs($this->owner)->test(Show::class, ['deposit' => $deposit])
            ->assertSee($points)
            ->assertSee(route('invoices.show', $deposit->invoice_id));

        $this->flour->withdraw($deposit, $this->cashier, '1', (string) Str::uuid());
        Livewire::actingAs($this->owner)->test(Show::class, ['deposit' => $deposit])->assertDontSee($points);
    }

    public function test_the_invoice_page_says_what_happens_to_the_deposit(): void
    {
        $deposit = $this->paid();

        Livewire::actingAs($this->owner)->test(InvoiceShow::class, ['invoice' => $deposit->invoice])
            ->call('startCancelling')
            ->set('reason', 'غيّر الزبون رأيه')
            ->set('refundShiftId', (string) $this->shift->id)
            ->call('review')
            ->assertSee("ويُلغى معها إيصال الطحين {$deposit->receipt_number}")
            ->call('cancel')
            ->assertHasNoErrors();

        $this->assertSame(FlourDepositStatus::Cancelled, $deposit->fresh()->status);

        // Once bread was taken, the page says why it cannot be cancelled.
        $other = $this->paid('10');
        $this->flour->withdraw($other, $this->cashier, '1', (string) Str::uuid());

        Livewire::actingAs($this->owner)->test(InvoiceShow::class, ['invoice' => $other->invoice])
            ->assertSee('وسُحب منه خبز، فلا تُلغى')
            ->assertDontSee('إلغاء الفاتورة');
    }
}
