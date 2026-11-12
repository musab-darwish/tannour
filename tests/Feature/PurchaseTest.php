<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Activity;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\MaterialService;
use App\Services\PurchaseService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Supplier $mill;

    private Material $flour;

    private Material $bags;

    private PurchaseService $purchases;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->mill = Supplier::factory()->create(['name' => 'مطحنة القدس']);
        $this->flour = Material::flour();
        $this->bags = app(MaterialService::class)->create($this->accountant, 'أكياس خبز', 'piece', '0');
        $this->purchases = app(PurchaseService::class);
        $this->stock = app(StockService::class);
    }

    /**
     * @param  list<array{material_id: int|string, quantity: string, total: string}>|null  $lines
     */
    private function buy(?array $lines = null, ?string $reference = null, ?string $token = null, ?string $date = null): Purchase
    {
        return $this->purchases->record(
            $this->accountant,
            $this->mill,
            $date ?? today()->toDateString(),
            $lines ?? [
                ['material_id' => $this->flour->id, 'quantity' => '500', 'total' => '1250'],
                ['material_id' => $this->bags->id, 'quantity' => '1000', 'total' => '45'],
            ],
            $token ?? (string) Str::uuid(),
            $reference,
        );
    }

    public function test_a_purchase_is_numbered_written_as_on_the_bill_and_brought_into_stock(): void
    {
        $purchase = $this->buy(reference: ' inv-٠٠٧ ');

        $this->assertSame(1, $purchase->number);
        $this->assertSame('INV-007', $purchase->supplier_reference);
        $this->assertSame('1295.00', $purchase->total);
        $this->assertSame('0.00', $purchase->paid);
        $this->assertSame(InvoiceStatus::Unpaid, $purchase->status);

        // 1000 bags for 45 shekels: 0.045 each, kept with four decimals.
        $bags = $purchase->items()->where('material_id', $this->bags->id)->sole();
        $this->assertSame('1000.000', $bags->quantity);
        $this->assertSame('45.00', $bags->total);
        $this->assertSame('0.0450', $bags->unit_price);
        $this->assertSame('2.5000', $purchase->items()->where('material_id', $this->flour->id)->sole()->unit_price);

        $this->assertSame('500.000', $this->stock->balance($this->flour));
        $this->assertSame('1000.000', $this->stock->balance($this->bags));
        $movement = StockMovement::query()->where('material_id', $this->bags->id)->sole();
        $this->assertSame(StockMovementType::Purchase, $movement->type);
        $this->assertSame(StockDirection::In, $movement->direction);
        $this->assertSame('مشتريات 1', $movement->sourceLabel());

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::PurchaseRecorded->value)->sole());
        $rows = collect($entry->changes())->keyBy('label');
        $this->assertSame('مشتريات 1', $entry->subjectName());
        $this->assertSame('مطحنة القدس', $rows['المورد']['new']);

        $this->assertSame(2, $this->buy()->number);
    }

    public function test_the_unit_price_rounds_half_up_to_four_places(): void
    {
        $this->assertSame('0.3333', PurchaseItem::unitPrice('1.00', '3.000'));
        $this->assertSame('0.6667', PurchaseItem::unitPrice('2.00', '3.000'));
        $this->assertSame('0.0000', PurchaseItem::unitPrice('0.00', '5.000'));
    }

    public function test_the_same_request_twice_records_one_purchase(): void
    {
        $token = (string) Str::uuid();

        $first = $this->buy(token: $token);
        $again = $this->buy(token: $token);

        $this->assertTrue($first->is($again));
        $this->assertSame(1, Purchase::count());
        $this->assertSame('500.000', $this->stock->balance($this->flour));

        // Someone else's token is not theirs to replay.
        $this->expectException(ValidationException::class);
        $this->purchases->record(User::factory()->create()->assignRole(DefaultRole::Accountant), $this->mill, today()->toDateString(), [], $token);
    }

    public function test_a_bad_line_leaves_nothing_behind(): void
    {
        $bad = [
            [['material_id' => 999, 'quantity' => '1', 'total' => '1'], 'lines.0.material_id'],
            [['material_id' => $this->bags->id, 'quantity' => '0', 'total' => '1'], 'lines.0.quantity'],
            [['material_id' => $this->bags->id, 'quantity' => '1.2345', 'total' => '1'], 'lines.0.quantity'],
            [['material_id' => $this->bags->id, 'quantity' => '1', 'total' => '1.005'], 'lines.0.total'],
            [['material_id' => $this->bags->id, 'quantity' => '1', 'total' => '-5'], 'lines.0.total'],
        ];

        foreach ($bad as [$line, $field]) {
            try {
                $this->buy([$line]);
                $this->fail("Accepted a line that should fail on {$field}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        try {
            $this->buy([
                ['material_id' => $this->bags->id, 'quantity' => '1', 'total' => '1'],
                ['material_id' => (string) $this->bags->id, 'quantity' => '2', 'total' => '2'],
            ]);
            $this->fail('Accepted the same material twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.material_id', $exception->errors());
        }

        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(1, $this->buy()->number);   // no number was used up
    }

    public function test_dates_suppliers_and_materials_must_be_usable(): void
    {
        $cases = [
            'future' => fn () => $this->buy(date: today()->addDay()->toDateString()),
            'a mistyped year' => fn () => $this->buy(date: today()->subYears(2)->toDateString()),
            'not a date' => fn () => $this->buy(date: '2026-02-30'),
            'no lines' => fn () => $this->buy([]),
            'archived supplier' => fn () => $this->purchases->record($this->accountant, Supplier::factory()->archived()->create(), today()->toDateString(), [['material_id' => $this->bags->id, 'quantity' => '1', 'total' => '1']], (string) Str::uuid()),
        ];

        foreach ($cases as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Accepted {$case}.");
            } catch (ValidationException) {
            }
        }

        app(MaterialService::class)->setActive($this->accountant, $this->bags, false);

        $this->expectException(ValidationException::class);
        $this->buy([['material_id' => $this->bags->id, 'quantity' => '1', 'total' => '1']]);
    }

    public function test_a_bill_from_last_week_is_recorded_with_its_date(): void
    {
        $purchase = $this->buy(date: today()->subDays(6)->toDateString());

        $this->assertTrue($purchase->purchased_on->isSameDay(today()->subDays(6)));
    }

    public function test_the_same_paper_twice_is_found_for_a_warning(): void
    {
        $first = $this->buy(reference: 'INV-7');

        $this->assertTrue($first->is($this->purchases->sameReference($this->mill, ' inv-٧ ')));
        $this->assertNull($this->purchases->sameReference(Supplier::factory()->create(), 'INV-7'));
        $this->assertNull($this->purchases->sameReference($this->mill, ''));
    }

    public function test_only_whoever_manages_purchases_records_them(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->purchases->record(User::factory()->create()->assignRole(DefaultRole::Cashier), $this->mill, today()->toDateString(), [], (string) Str::uuid());
    }

    public function test_a_recorded_purchase_is_never_rewritten_or_deleted(): void
    {
        $purchase = $this->buy();
        $item = $purchase->items()->first();

        foreach ([fn () => $purchase->update(['total' => '1.00']), fn () => $purchase->delete(), fn () => $item->delete()] as $change) {
            try {
                $change();
                $this->fail('A recorded purchase changed through its model.');
            } catch (LogicException) {
            }
        }

        $database = [
            fn () => DB::table('purchases')->where('id', $purchase->id)->update(['total' => '1.00']),
            fn () => DB::table('purchases')->where('id', $purchase->id)->update(['supplier_id' => Supplier::factory()->create()->id]),
            fn () => DB::table('purchases')->where('id', $purchase->id)->delete(),
            fn () => DB::table('purchase_items')->where('id', $item->id)->update(['quantity' => '1']),
            fn () => DB::table('purchase_items')->where('id', $item->id)->delete(),
            fn () => DB::table('purchases')->where('id', $purchase->id)->update(['paid' => '2000.00']),
        ];

        foreach ($database as $change) {
            try {
                $change();
                $this->fail('The database let a recorded purchase change.');
            } catch (QueryException) {
            }
        }

        // What is allowed to move: how much was paid, as payments come.
        DB::table('purchases')->where('id', $purchase->id)->update(['paid' => '100.00', 'status' => 'partially_paid']);
        $this->assertSame('1195.00', $purchase->fresh()->due());
    }

    public function test_a_line_s_price_must_match_its_total_in_the_database(): void
    {
        $purchase = $this->buy();

        $this->expectException(QueryException::class);
        DB::table('purchase_items')->insert([
            'purchase_id' => $purchase->id,
            'material_id' => app(MaterialService::class)->create($this->accountant, 'ملح', 'kg', '0')->id,
            'quantity' => '10',
            'total' => '50',
            'unit_price' => '9.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
