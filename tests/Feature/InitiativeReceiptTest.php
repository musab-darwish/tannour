<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Livewire\Initiatives\Show;
use App\Livewire\Materials\Show as MaterialShow;
use App\Models\Activity;
use App\Models\DrawerMovement;
use App\Models\Initiative;
use App\Models\InitiativeReceipt;
use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\FlourService;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReceiptService;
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

class InitiativeReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Initiative $initiative;

    private InitiativeReceiptService $receipts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->initiative = Initiative::factory()->create(['name' => 'خبز الشتاء']);
        $this->receipts = app(InitiativeReceiptService::class);
    }

    private function receive(?Material $material, string $quantity, ?string $token = null, ?Initiative $initiative = null): InitiativeReceipt
    {
        return $this->receipts->receive($this->accountant, $initiative ?? $this->initiative, $material, $quantity, $token ?? (string) Str::uuid());
    }

    public function test_flour_enters_the_store_but_is_not_the_bakerys(): void
    {
        $flour = Material::flour();
        app(StockService::class)->record($flour, StockDirection::In, '40', StockMovementType::StockCount, $this->accountant);

        $this->receive($flour, '١٠٠٫٥');
        $this->receive($flour, '20', initiative: Initiative::factory()->create());

        $this->assertSame('100.500', app(InitiativeBalanceService::class)->flourOf($this->initiative));
        $this->assertSame(
            ['in_store' => '160.500', 'owed' => '0.000', 'initiatives' => '120.500', 'bakery' => '40.000'],
            app(FlourService::class)->flourHeld(),
        );
    }

    public function test_another_material_enters_the_store_and_not_the_flour(): void
    {
        $fuel = Material::factory()->create();
        $this->receive($fuel, '50');

        $this->assertSame('50.000', app(StockService::class)->balance($fuel));
        $this->assertSame('0.000', app(InitiativeBalanceService::class)->flourOf($this->initiative));
    }

    public function test_money_touches_neither_the_store_nor_a_drawer(): void
    {
        $this->receive(null, '1000.5');

        $this->assertSame('1000.50', $this->receipts->moneyReceived($this->initiative));
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(0, DrawerMovement::count());
    }

    public function test_the_same_request_twice_is_recorded_once(): void
    {
        $token = (string) Str::uuid();
        $first = $this->receive(Material::flour(), '25', $token);

        $this->assertTrue($this->receive(Material::flour(), '25', $token)->is($first));
        $this->assertSame('25.000', app(StockService::class)->balance(Material::flour()));
        $this->assertSame(1, Activity::where('description', ActivityDescription::DonationReceived->value)->count());
    }

    public function test_what_is_refused(): void
    {
        $off = Material::factory()->create(['is_active' => false]);

        foreach ([
            [Material::flour(), '0'], [Material::flour(), '-5'], [Material::flour(), '1.2345'], [Material::flour(), 'abc'],
            [null, '10.555'], [null, '0'], [null, ''], [$off, '5'],
        ] as [$material, $quantity]) {
            try {
                $this->receive($material, $quantity);
                $this->fail("Accepted «{$quantity}».");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, InitiativeReceipt::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_mistake_is_cancelled_once_and_leaves_the_store(): void
    {
        $receipt = $this->receive(Material::flour(), '500');
        $this->receive(Material::flour(), '50');

        $this->receipts->cancel($this->accountant, $receipt, 'كُتب 500 بدل 50');

        $this->assertSame('50.000', app(StockService::class)->balance(Material::flour()));
        $this->assertSame('50.000', app(InitiativeBalanceService::class)->flourOf($this->initiative));

        $this->expectException(ValidationException::class);
        $this->receipts->cancel($this->accountant, $receipt, 'مرة ثانية بالخطأ');
    }

    public function test_what_the_store_no_longer_holds_cannot_be_cancelled(): void
    {
        $receipt = $this->receive(Material::flour(), '50');
        app(StockService::class)->record(Material::flour(), StockDirection::Out, '10', StockMovementType::Production, $this->accountant);

        Livewire::actingAs($this->accountant)->test(Show::class, ['initiative' => $this->initiative])
            ->call('startCancelling', $receipt->id)
            ->set('cancelReason', 'سُجّل مرتين')
            ->call('cancel')
            ->assertHasErrors('cancelReason');

        $this->assertFalse($receipt->fresh()->isCancelled());
        $this->assertSame('40.000', app(StockService::class)->balance(Material::flour()));
    }

    public function test_the_database_keeps_a_receipt_as_it_was(): void
    {
        $receipt = $this->receive(null, '100');

        foreach ([
            fn () => DB::table('initiative_receipts')->where('id', $receipt->id)->update(['amount' => '900']),
            fn () => DB::table('initiative_receipts')->where('id', $receipt->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database let it through.');
            } catch (QueryException) {
                $this->assertSame('100.00', $receipt->fresh()->amount);
            }
        }
    }

    public function test_only_whoever_manages_initiatives_receives_or_cancels(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $receipt = $this->receive(null, '100');

        $this->actingAs($cashier)->get(route('initiatives.show', $this->initiative))->assertForbidden();

        foreach ([
            fn () => $this->receipts->receive($cashier, $this->initiative, null, '5', (string) Str::uuid()),
            fn () => $this->receipts->cancel($cashier, $receipt, 'بلا صلاحية'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The service let the cashier through.');
            } catch (AuthorizationException) {
                $this->assertSame(1, InitiativeReceipt::query()->standing()->count());
            }
        }
    }

    public function test_the_screen_records_and_cancels_and_the_material_says_where_it_came_from(): void
    {
        $page = Livewire::actingAs($this->accountant)->test(Show::class, ['initiative' => $this->initiative])
            ->call('receive')->assertHasErrors('material')
            ->set('material', (string) Material::flour()->id)->call('receive')->assertHasErrors('quantity')
            ->set('quantity', '75')->set('notes', 'شاحنة الصباح')->call('receive')->assertHasNoErrors()
            ->assertSet('quantity', '')->assertSee(['75 كغ طحين', 'شاحنة الصباح'])
            ->set('material', 'money')->set('quantity', '300')->call('receive')->assertHasNoErrors();

        $this->assertSame(2, InitiativeReceipt::count());
        Livewire::actingAs($this->accountant)->test(MaterialShow::class, ['material' => Material::flour()])
            ->assertSee(['تبرع من جهة داعمة', 'مبادرة خبز الشتاء']);

        $page->call('startCancelling', InitiativeReceipt::query()->whereNotNull('amount')->sole()->id)
            ->set('cancelReason', 'لا')->call('cancel')->assertHasErrors('cancelReason')
            ->set('cancelReason', 'سُجّل مرتين')->call('cancel')->assertHasNoErrors()
            ->assertSee('ملغى: سُجّل مرتين');

        // Another initiative's receipt is out of this page's reach.
        $other = $this->receive(null, '10', initiative: Initiative::factory()->create());
        $page->call('startCancelling', $other->id)->set('cancelReason', 'ليس من هنا')->call('cancel')->assertNotFound();
    }
}
