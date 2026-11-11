<?php

namespace Tests\Feature;

use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Material $flour;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->flour = Material::flour();
        $this->stock = app(StockService::class);
    }

    private function move(StockDirection $direction, string $quantity, ?Material $material = null): StockMovement
    {
        return $this->stock->record($material ?? $this->flour, $direction, $quantity, StockMovementType::FlourDeposit, $this->user);
    }

    public function test_every_bakery_starts_with_flour_by_the_kilo_and_nothing_in_stock(): void
    {
        $this->assertSame('طحين', $this->flour->name);
        $this->assertSame(Unit::Kilogram, $this->flour->unit);
        $this->assertSame('0.000', $this->stock->balance($this->flour));
    }

    public function test_the_balance_is_everything_in_minus_everything_out(): void
    {
        $this->move(StockDirection::In, '25.5');
        $this->move(StockDirection::In, '50');
        $this->move(StockDirection::Out, '10.250');

        $this->assertSame('65.250', $this->stock->balance($this->flour));

        // Each material counts on its own.
        $yeast = Material::factory()->create(['name' => 'خميرة']);
        $this->move(StockDirection::In, '2', $yeast);
        $this->assertSame('2.000', $this->stock->balance($yeast));
        $this->assertSame('65.250', $this->stock->balance($this->flour));
    }

    public function test_the_balance_at_an_earlier_moment(): void
    {
        $this->travelTo(now()->subDay());
        $this->move(StockDirection::In, '25');
        $this->travelBack();
        $this->move(StockDirection::In, '25');

        $this->assertSame('25.000', $this->stock->balance($this->flour, now()->subHours(12)));
        $this->assertSame('50.000', $this->stock->balance($this->flour));
    }

    public function test_stock_never_goes_below_zero(): void
    {
        $this->move(StockDirection::In, '10');

        try {
            $this->move(StockDirection::Out, '10.001');
            $this->fail('More flour left than was in the store.');
        } catch (ValidationException $exception) {
            $this->assertSame('لا يكفي المخزون: في المخزن 10 كغ من طحين.', $exception->errors()['quantity'][0]);
        }

        $this->move(StockDirection::Out, '10');
        $this->assertSame('0.000', $this->stock->balance($this->flour));
    }

    public function test_quantities_are_validated(): void
    {
        foreach (['0', '-1', 'abc', '1.0001', '1000000'] as $quantity) {
            try {
                $this->move(StockDirection::In, $quantity);
                $this->fail("Accepted [{$quantity}].");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_movement_keeps_its_cause(): void
    {
        $movement = $this->stock->record($this->flour, StockDirection::In, '25', StockMovementType::FlourDeposit, $this->user, $this->user, ' تجربة ');

        $this->assertTrue($movement->source->is($this->user));
        $this->assertSame('تجربة', $movement->note);
        $this->assertSame(StockMovementType::FlourDeposit, $movement->fresh()->type);
    }

    public function test_movements_never_change_or_disappear(): void
    {
        $movement = $this->move(StockDirection::In, '25');

        foreach ([fn () => $movement->update(['quantity' => '1']), fn () => $movement->delete(), fn () => $this->flour->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('Stock history was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([fn () => DB::table('stock_movements')->update(['quantity' => '1']), fn () => DB::table('stock_movements')->delete()] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to stock history.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('25.000', $this->stock->balance($this->flour));
    }
}
