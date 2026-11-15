<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\QualityRating;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\FlourService;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/**
 * Part 5.6: the daily bread count. What should be left since the previous
 * count (opening + produced − sold − withdrawn − waste) against what the
 * monitor weighs.
 */
class ProductCountTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $monitor;

    private User $cashier;

    private User $baker;

    private Product $bread;

    private ProductCountService $counts;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 17 November 2026, 21:00 in Gaza.
        $this->travelTo(Carbon::parse('2026-11-17 21:00', 'Asia/Gaza'));

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->monitor = User::factory()->create(['name' => 'أم خالد'])->assignRole(DefaultRole::Monitor);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->bread = Product::query()->where('name', 'خبز بلدي')->sole();
        $this->counts = app(ProductCountService::class);

        Price::factory()->ofType(PriceType::BreadPerKg, '6.50')->forProduct($this->bread)->startingAt(now()->subDay())->create(['created_by' => $this->owner->id]);
        Price::factory()->ofType(PriceType::BakingFeePerKg, '2.00')->startingAt(now()->subDay())->create(['product_id' => null, 'created_by' => $this->owner->id]);
        app(StockService::class)->record(Material::flour(), StockDirection::In, '1000', StockMovementType::Purchase, $this->owner);
        app(ShiftService::class)->open($this->cashier, '100.00');
    }

    private function at(string $moment): void
    {
        $this->travelTo(Carbon::parse($moment, 'Asia/Gaza'));
    }

    private function weigh(string $actual, string $waste = '', string $reason = '', ?User $by = null): ProductCount
    {
        return $this->counts->record($by ?? $this->monitor, $this->bread, $actual, $waste, $reason, (string) Str::uuid());
    }

    private function bake(string $bread): ProductionBatch
    {
        return app(ProductionService::class)->record($this->baker, $this->bread, '50', $bread, '0', [], (string) Str::uuid());
    }

    /** A cash sale; a shift left open from an earlier day is closed first, as the cashier would. */
    private function sell(string $kg): Invoice
    {
        $shifts = app(ShiftService::class);
        $shift = $shifts->openShiftOf($this->cashier);

        if ($shift !== null && $shift->isLeftOver()) {
            $shifts->close($shift, $this->cashier, $shifts->expectedCash($shift), '0.00');
            $shifts->open($this->cashier, '0.00');
        }

        return app(SaleService::class)->sellDirect($this->cashier, (string) Str::uuid(), $kg, PaymentMethod::Cash);
    }

    /** A customer's flour deposit, paid, with its bread balance open. */
    private function withdraw(string $kg)
    {
        $flour = app(FlourService::class);
        $deposit = $flour->receive($this->cashier, Customer::factory()->create(), '25', FlourPricingMode::PerKilogram);
        $flour->inspect($deposit, $this->owner, true);
        $deposit = $flour->pay($deposit, $this->cashier, (string) Str::uuid(), PaymentMethod::Cash);

        return $flour->withdraw($deposit, $this->cashier, $kg, (string) Str::uuid());
    }

    public function test_the_first_count_of_a_bread_is_its_opening_balance(): void
    {
        try {
            $this->weigh('10', '1', 'بائت');
            $this->fail('An opening balance took waste.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('waste_kg', $exception->errors());
        }

        $this->assertTrue($this->counts->preview($this->bread)['is_opening']);

        $opening = $this->weigh('١٠٫٥');

        $this->assertTrue($opening->is_opening);
        $this->assertSame('2026-11-17', $opening->work_day->toDateString());
        $this->assertSame('10.500', $opening->opening_kg);
        $this->assertSame('10.500', $opening->expected_kg);
        $this->assertSame('10.500', $opening->actual_kg);
        $this->assertSame('0.000', $opening->difference_kg);
        $this->assertSame(1, Activity::where('description', ActivityDescription::ProductOpeningCounted->value)->count());
    }

    public function test_a_count_compares_what_is_left_with_the_records_since_the_last_one(): void
    {
        $this->weigh('10');   // the opening, Tuesday 21:00

        $this->at('2026-11-17 22:00');
        $this->sell('1');   // after the opening: this count's

        $this->at('2026-11-18 05:00');
        $verified = $this->bake('47');
        $pending = $this->bake('30');
        $rejected = $this->bake('45');
        app(ProductionService::class)->verify($this->monitor, $verified, QualityRating::Good);
        app(ProductionService::class)->reject($this->monitor, $rejected, 'الأوزان غير صحيحة');

        $this->at('2026-11-18 09:00');
        $this->sell('2');
        $cancelled = $this->sell('3');
        app(CancellationService::class)->cancel($cancelled, $this->owner, 'الوزن كُتب خطأ', PaymentMethod::Cash, app(ShiftService::class)->openShiftOf($this->cashier));

        $this->at('2026-11-18 10:00');
        $withdrawal = $this->withdraw('6');
        app(FlourService::class)->correctWithdrawal($withdrawal, $this->owner, '1', 'كُتب 6 بدل 5');   // 5 handed out in the end

        // 10 + 47 + 30 − (1 + 2) − 5 − 1.5 = 77.5 should be left; 76 is.
        $this->at('2026-11-18 21:00');
        $preview = $this->counts->preview($this->bread);
        $count = $this->weigh('76', '1.5', 'خبز بائت من الأمس');

        $this->at('2026-11-18 21:30');
        $this->sell('4');   // after the count: the next one's

        $this->assertFalse($count->is_opening);
        $this->assertSame('2026-11-18', $count->work_day->toDateString());
        $this->assertSame('10.000', $count->opening_kg);
        $this->assertSame('77.000', $count->produced_kg);
        $this->assertSame('3.000', $count->sold_kg);
        $this->assertSame('5.000', $count->withdrawn_kg);
        $this->assertSame('0.000', $count->delivered_kg);
        $this->assertSame('0.000', $count->distributed_kg);
        $this->assertSame('1.500', $count->waste_kg);
        $this->assertSame('خبز بائت من الأمس', $count->waste_reason);
        $this->assertSame('77.500', $count->expected_kg);
        $this->assertSame('76.000', $count->actual_kg);
        $this->assertSame('-1.500', $count->difference_kg);

        foreach (['opening', 'produced', 'sold', 'withdrawn'] as $part) {
            $this->assertSame($count->{"{$part}_kg"}, $preview[$part], "The preview's {$part}.");
        }

        $this->assertTrue($this->counts->preview($this->bread)['counted_today']);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::ProductCounted->value)->sole());
        $changes = collect($entry->changes())->keyBy('label');
        $this->assertSame('77.5 كغ', $changes['المتبقي المتوقع']['new']);
        $this->assertSame('-1.5 كغ', $changes['الفرق']['new']);
        $this->assertSame('خبز بلدي ليوم 18 نوفمبر', $entry->subjectName());
        $this->assertNotNull($pending->fresh());
    }

    public function test_the_next_count_starts_from_what_this_one_found(): void
    {
        $this->weigh('10');

        $this->at('2026-11-18 20:00');
        $this->sell('2');
        $this->weigh('7');   // expected 8: 1 missing

        $this->at('2026-11-19 20:00');
        $this->bake('40');
        $next = $this->weigh('47');

        $this->assertSame('7.000', $next->opening_kg);   // what was found, not what was expected
        $this->assertSame('0.000', $next->sold_kg);   // yesterday's sale stays yesterday's
        $this->assertSame('47.000', $next->expected_kg);
        $this->assertSame('0.000', $next->difference_kg);
    }

    public function test_a_closed_day_is_covered_by_the_next_count(): void
    {
        $this->weigh('10');

        $this->at('2026-11-18 20:00');   // a day with no count
        $this->sell('2');

        $this->at('2026-11-19 20:00');
        $this->sell('3');
        $count = $this->weigh('5');

        $this->assertSame('5.000', $count->sold_kg);
        $this->assertSame('0.000', $count->difference_kg);
    }

    public function test_a_cancellation_after_the_count_leaves_it_as_it_was(): void
    {
        $this->weigh('10');

        $this->at('2026-11-18 20:00');
        $invoice = $this->sell('2');
        $count = $this->weigh('8');

        $this->at('2026-11-18 20:30');
        app(CancellationService::class)->cancel($invoice, $this->owner, 'الوزن كُتب خطأ', PaymentMethod::Cash, app(ShiftService::class)->openShiftOf($this->cashier));

        $this->assertSame('2.000', $count->fresh()->sold_kg);
        $this->assertSame('0.000', $count->fresh()->difference_kg);

        $this->at('2026-11-19 20:00');
        $this->assertSame('0.000', $this->counts->preview($this->bread)['sold']);   // nor does the next count take it back
    }

    public function test_one_count_per_bread_per_working_day(): void
    {
        $this->weigh('10');   // Tuesday 21:00

        foreach (['2026-11-17 23:00', '2026-11-18 03:59'] as $moment) {   // still Tuesday's working day
            $this->at($moment);

            try {
                $this->weigh('10');
                $this->fail("Counted twice on one working day, at {$moment}.");
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('في يوم العمل هذا', $exception->validator->errors()->first('actual_kg'));
            }
        }

        $this->at('2026-11-18 04:00');
        $this->assertSame('2026-11-18', $this->weigh('10')->work_day->toDateString());
        $this->assertSame(2, ProductCount::query()->count());
    }

    public function test_bad_input_is_refused_and_the_same_request_counts_once(): void
    {
        $bad = [
            ['actual' => '', 'waste' => '', 'reason' => '', 'field' => 'actual_kg'],
            ['actual' => '-1', 'waste' => '', 'reason' => '', 'field' => 'actual_kg'],
            ['actual' => '10.1234', 'waste' => '', 'reason' => '', 'field' => 'actual_kg'],
            ['actual' => '10000', 'waste' => '', 'reason' => '', 'field' => 'actual_kg'],
            ['actual' => '10', 'waste' => 'abc', 'reason' => '', 'field' => 'waste_kg'],
        ];

        foreach ($bad as $input) {
            try {
                $this->weigh($input['actual'], $input['waste'], $input['reason']);
                $this->fail("Counted [{$input['actual']}].");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($input['field'], $exception->errors());
            }
        }

        $this->weigh('10');
        $this->at('2026-11-18 21:00');

        try {
            $this->weigh('9', '1', '  ');
            $this->fail('Waste without a reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('waste_reason', $exception->errors());
        }

        try {
            $this->counts->record($this->monitor, $this->bread, '9', '', '', 'not-a-token');
            $this->fail('A bad token went through.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('request', $exception->errors());
        }

        $token = (string) Str::uuid();
        $first = $this->counts->record($this->monitor, $this->bread, '9', '', '', $token);
        $again = $this->counts->record($this->monitor, $this->bread, '9', '', '', $token);
        $this->assertTrue($again->is($first));

        $this->expectException(ValidationException::class);
        $this->counts->record($this->owner, $this->bread, '9', '', '', $token);   // a token belongs to whoever sent it
    }

    public function test_only_whoever_counts_bread_does_it(): void
    {
        foreach ([$this->cashier, $this->baker] as $user) {
            try {
                $this->weigh('10', by: $user);
                $this->fail('Counted without the permission.');
            } catch (AuthorizationException) {
            }
        }

        $this->assertSame(0, ProductCount::query()->count());
        $this->assertTrue($this->weigh('10', by: $this->owner)->is_opening);
    }

    public function test_a_count_is_final_and_the_database_keeps_its_sum_honest(): void
    {
        $count = $this->weigh('10');

        foreach ([fn () => $count->update(['actual_kg' => '20']), fn () => $count->delete()] as $change) {
            try {
                $change();
                $this->fail('A count changed through its model.');
            } catch (LogicException) {
            }
        }

        $row = [
            'product_id' => $this->bread->id, 'work_day' => '2026-11-20', 'counted_at' => now(), 'is_opening' => false,
            'opening_kg' => '10', 'produced_kg' => '5', 'sold_kg' => '3', 'withdrawn_kg' => '0', 'delivered_kg' => '0',
            'distributed_kg' => '0', 'waste_kg' => '0', 'expected_kg' => '12', 'actual_kg' => '12', 'difference_kg' => '0',
            'counted_by' => $this->monitor->id, 'request_token' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ];

        $database = [
            fn () => DB::table('product_counts')->where('id', $count->id)->update(['actual_kg' => '20', 'opening_kg' => '20', 'expected_kg' => '20']),
            fn () => DB::table('product_counts')->where('id', $count->id)->delete(),
            fn () => DB::table('product_counts')->insert([...$row, 'expected_kg' => '13', 'difference_kg' => '-1']),   // the sum does not add up
            fn () => DB::table('product_counts')->insert([...$row, 'difference_kg' => '1']),   // nor the difference
            fn () => DB::table('product_counts')->insert([...$row, 'waste_kg' => '1', 'expected_kg' => '11', 'difference_kg' => '1']),   // waste without a reason
            fn () => DB::table('product_counts')->insert([...$row, 'is_opening' => true]),   // an opening with sales
        ];

        foreach ($database as $change) {
            try {
                $change();
                $this->fail('The database let a count through.');
            } catch (QueryException) {
            }
        }

        DB::table('product_counts')->insert($row);   // the same row, adding up, goes in
        $this->assertSame('10.000', $count->fresh()->actual_kg);
    }
}
