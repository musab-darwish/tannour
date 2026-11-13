<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Stock as the sum of its movements. A balance is never stored or edited:
 * it is worked out from what came in and went out, so it always has a
 * history behind it.
 *
 * Recording a movement locks the material's row: two movements of the same
 * material wait for each other, and an outgoing one checks the balance it
 * would leave with nothing else moving at the same moment. Stock never goes
 * below zero, except through baking (see record()).
 */
class StockService
{
    /** Largest single movement accepted, as a guard against a slipped finger. */
    public const string MAX_QUANTITY = '999999.999';

    /**
     * What is in stock now (or at $at): everything in, minus everything out.
     */
    /**
     * Take spoiled, spilled or broken stock out of the store, with the
     * reason. Whoever manages purchases does it; it is an exception, so it
     * goes to the activity log too. Never more than what is in stock.
     */
    public function writeOff(Material $material, User $by, string $quantity, string $reason): StockMovement
    {
        Gate::forUser($by)->authorize('manage', Material::class);

        $quantity = Numbers::normalizeDigits(trim($quantity));
        $reason = trim($reason);

        $this->ensureValidQuantity($quantity);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب التلف (من 3 أحرف حتى 200): رطوبة، انسكب، فأر...']);
        }

        return DB::transaction(function () use ($material, $by, $quantity, $reason): StockMovement {
            $movement = $this->record($material, StockDirection::Out, $quantity, StockMovementType::Damage, $by, note: $reason);

            ActivityLog::record(ActivityDescription::StockWrittenOff, $material, [
                'attributes' => [
                    'stock_quantity' => Numbers::trimDecimal($movement->quantity).' '.$material->unit->symbol(),
                    'note' => $reason,
                ],
            ], causer: $by);

            return $movement;
        });
    }

    /**
     * A material's movements, newest first, each with `balance_after`: the
     * balance right after it, worked out by the database over all of the
     * material's movements in the order they happened (a window function),
     * so it is right on every page.
     *
     * @return Builder<StockMovement>
     */
    public function history(Material $material): Builder
    {
        return StockMovement::query()
            ->where('material_id', $material->id)
            ->select('stock_movements.*')
            ->selectRaw('SUM(CASE WHEN direction = ? THEN quantity ELSE -quantity END) OVER (ORDER BY id) AS balance_after', [StockDirection::In->value])
            ->orderByDesc('id');
    }

    /**
     * What a unit of each material costs: the weighted average of every
     * purchase of it that was not cancelled, all that was paid ÷ all that
     * was bought, rounded half up to four places. A material never bought
     * is not listed (no cost known).
     *
     * @param  list<int>|null  $materialIds  null: every material
     * @return array<int, string> keyed by material id
     */
    public function averageCosts(?array $materialIds = null): array
    {
        return DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.status', '!=', InvoiceStatus::Cancelled->value)
            ->when($materialIds !== null, fn ($query) => $query->whereIn('purchase_items.material_id', $materialIds))
            ->groupBy('purchase_items.material_id')
            ->selectRaw('purchase_items.material_id, SUM(purchase_items.total) AS paid, SUM(purchase_items.quantity) AS bought')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->material_id => bcround(bcdiv((string) $row->paid, (string) $row->bought, 8), 4),
            ])
            ->all();
    }

    /**
     * Every material's balance at once, in one query: in − out, keyed by
     * material id. A material that never moved is not listed (its balance
     * is zero).
     *
     * @return array<int, string>
     */
    public function balances(): array
    {
        return StockMovement::query()
            ->selectRaw('material_id, SUM(CASE WHEN direction = ? THEN quantity ELSE -quantity END) AS balance', [StockDirection::In->value])
            ->groupBy('material_id')
            ->toBase()
            ->pluck('balance', 'material_id')
            ->map(fn (mixed $balance): string => bcadd((string) $balance, '0', 3))
            ->all();
    }

    public function balance(Material $material, ?DateTimeInterface $at = null): string
    {
        $sum = fn (StockDirection $direction): string => bcadd((string) StockMovement::query()
            ->where('material_id', $material->id)
            ->where('direction', $direction)
            ->when($at !== null, fn ($query) => $query->where('created_at', '<=', $at))
            ->sum('quantity'), '0', 3);

        return bcsub($sum(StockDirection::In), $sum(StockDirection::Out), 3);
    }

    /**
     * Record a movement. Never takes stock below zero: what is not in the
     * store cannot leave it. Call it inside the transaction of the operation
     * that causes it (a deposit, a purchase...), with that operation as the
     * source, so both are saved or neither.
     */
    public function record(
        Material $material,
        StockDirection $direction,
        string $quantity,
        StockMovementType $type,
        User $by,
        ?Model $source = null,
        ?string $note = null,
        bool $mayGoBelowZero = false,
    ): StockMovement {
        $this->ensureValidQuantity($quantity);

        return DB::transaction(function () use ($material, $direction, $quantity, $type, $by, $source, $note, $mayGoBelowZero): StockMovement {
            $material = Material::query()->lockForUpdate()->findOrFail($material->id);

            // Only baking may go below zero: losing the record of what was baked
            // because a purchase was never entered would be worse than a negative
            // balance, which the stock screen flags in red until it is put right.
            if (! $mayGoBelowZero && $direction === StockDirection::Out && bccomp($quantity, $this->balance($material), 3) > 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'لا يكفي المخزون: في المخزن '.Numbers::trimDecimal($this->balance($material))." {$material->unit->symbol()} من {$material->name}.",
                ]);
            }

            return StockMovement::create([
                'material_id' => $material->id,
                'direction' => $direction,
                'quantity' => $quantity,
                'type' => $type,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'user_id' => $by->id,
            ]);
        });
    }

    private function ensureValidQuantity(string $quantity): void
    {
        $valid = preg_match('/^\d{1,6}(\.\d{1,3})?$/', $quantity) === 1
            && bccomp($quantity, '0', 3) > 0
            && bccomp($quantity, self::MAX_QUANTITY, 3) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                'quantity' => 'الكمية رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.',
            ]);
        }
    }
}
