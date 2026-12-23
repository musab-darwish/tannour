<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Initiative;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Illuminate\Support\Facades\Gate;

/**
 * What came into the store and went out of it over a period, where the
 * flour came from and whose flour was baked, and what the stock counts
 * found.
 *
 * A movement belongs to the working day it was recorded; a count's
 * adjustment is recorded when the count is approved, so it falls on that
 * day. A cancellation is taken off what it cancels (a cancelled purchase
 * off purchases, a rejected batch off production), never shown as a
 * movement of its own. The opening balance is everything before the
 * period, so the closing one always matches the stock screen.
 *
 * Values in shekels, at each material's weighted average cost, only for
 * whoever may see costs, as on the stock screen.
 */
class StockReportService
{
    /**
     * The columns of the movement table: each nets a kind of movement with
     * its own cancellation. In: + ; out: − (shown positive).
     *
     * @var array<string, array{label: string, in: list<StockMovementType>, out: list<StockMovementType>}>
     */
    public const array KINDS = [
        'purchased' => ['label' => 'مشتريات', 'in' => [StockMovementType::Purchase], 'out' => [StockMovementType::PurchaseCancelled]],
        'deposited' => ['label' => 'طحين زبائن', 'in' => [StockMovementType::FlourDeposit], 'out' => [StockMovementType::FlourDepositReturn]],
        'donated' => ['label' => 'تبرعات مبادرات', 'in' => [StockMovementType::Donation], 'out' => [StockMovementType::DonationCancelled]],
        'baked' => ['label' => 'إنتاج', 'in' => [StockMovementType::ProductionReturn], 'out' => [StockMovementType::Production]],
        'damaged' => ['label' => 'تالف', 'in' => [], 'out' => [StockMovementType::Damage]],
        'counted' => ['label' => 'تسوية جرد', 'in' => [StockMovementType::StockCount], 'out' => [StockMovementType::StockCount]],
    ];

    public function __construct(
        private readonly StockService $stock,
        private readonly FlourService $flour,
    ) {}

    /**
     * @return array{
     *     materials: list<array{material: Material, opening: string, kinds: array<string, string>, closing: string, cost: ?string, value: ?string, counted_value: ?string, damaged_value: ?string}>,
     *     negative: list<array{material: Material, balance: string}>,
     *     flour: array{came: array{purchased: string, deposited: string, donated: string}, baked: list<array{label: string, kg: string}>, baked_total: string, held: array{in_store: string, owed: string, initiatives: string, bakery: string}},
     *     counts: list<array{count: StockCount, differences: list<array{material: Material, difference: string, value: ?string}>}>,
     *     sees_costs: bool,
     *     value: ?string,
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $seesCosts = Gate::forUser($by)->allows('viewCosts', Material::class);
        $costs = $seesCosts ? $this->stock->averageCosts() : [];
        $materials = Material::query()->orderBy('id')->get()->keyBy('id');
        $balancesNow = $this->stock->balances();

        $before = StockMovement::query()
            ->where('created_at', '<', $period->start())
            ->selectRaw('material_id, SUM(CASE WHEN direction = ? THEN quantity ELSE -quantity END) AS balance', [StockDirection::In->value])
            ->groupBy('material_id')
            ->toBase()
            ->pluck('balance', 'material_id');

        $moved = StockMovement::query()
            ->where('created_at', '>=', $period->start())
            ->where('created_at', '<', $period->end())
            ->selectRaw('material_id, type, direction, SUM(quantity) AS quantity')
            ->groupBy('material_id', 'type', 'direction')
            ->toBase()
            ->get()
            ->groupBy('material_id');

        $value = fn (string $quantity, int $materialId): ?string => isset($costs[$materialId]) ? bcround(bcmul($quantity, $costs[$materialId], 6), 2) : null;
        $rows = [];

        foreach ($moved as $materialId => $movements) {
            $material = $materials[$materialId];
            $opening = bcadd((string) ($before[$materialId] ?? '0'), '0', 3);
            $kinds = [];

            foreach (self::KINDS as $key => $kind) {
                $sum = '0.000';

                foreach ($movements as $movement) {
                    $type = StockMovementType::from($movement->type);
                    $in = $movement->direction === StockDirection::In->value;

                    if ($in && in_array($type, $kind['in'], true)) {
                        $sum = bcadd($sum, (string) $movement->quantity, 3);
                    } elseif (! $in && in_array($type, $kind['out'], true)) {
                        $sum = bcsub($sum, (string) $movement->quantity, 3);
                    }
                }

                // Out-going kinds read as positive quantities taken out.
                $kinds[$key] = in_array($key, ['baked', 'damaged'], true) ? bcmul($sum, '-1', 3) : $sum;
            }

            $closing = bcadd($opening, array_reduce(
                array_keys($kinds),
                fn (string $net, string $key): string => in_array($key, ['baked', 'damaged'], true) ? bcsub($net, $kinds[$key], 3) : bcadd($net, $kinds[$key], 3),
                '0.000',
            ), 3);

            $rows[] = [
                'material' => $material,
                'opening' => $opening,
                'kinds' => $kinds,
                'closing' => $closing,
                'cost' => $costs[$materialId] ?? null,
                'value' => $value($closing, $materialId),
                'counted_value' => $value($kinds['counted'], $materialId),
                'damaged_value' => $value($kinds['damaged'], $materialId),
            ];
        }

        $negative = collect($balancesNow)
            ->filter(fn (string $balance): bool => bccomp($balance, '0', 3) < 0)
            ->map(fn (string $balance, int $materialId): array => ['material' => $materials[$materialId], 'balance' => $balance])
            ->values()
            ->all();

        $held = $this->flour->flourHeld();

        return [
            'materials' => $rows,
            'negative' => $negative,
            'flour' => $this->flour($rows, $period, $held),
            'counts' => $this->counts($period, $value),
            'sees_costs' => $seesCosts,
            'value' => $seesCosts ? $this->stockValue($balancesNow, $costs, $held['bakery']) : null,
        ];
    }

    /**
     * The flour that came in, by where from; the flour baked, by whose it
     * was; and how what the store holds now splits.
     *
     * @param  list<array{material: Material, opening: string, kinds: array<string, string>, closing: string, cost: ?string, value: ?string, counted_value: ?string, damaged_value: ?string}>  $rows
     * @param  array{in_store: string, owed: string, initiatives: string, bakery: string}  $held
     * @return array{came: array{purchased: string, deposited: string, donated: string}, baked: list<array{label: string, kg: string}>, baked_total: string, held: array{in_store: string, owed: string, initiatives: string, bakery: string}}
     */
    private function flour(array $rows, ReportPeriod $period, array $held): array
    {
        $flourId = Material::flour()->id;
        $row = collect($rows)->first(fn (array $row): bool => $row['material']->id === $flourId);

        $hour = WorkDay::startHour();
        $baked = ProductionBatch::query()
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified])
            ->whereRaw('DATE(DATE_SUB(produced_at, INTERVAL ? HOUR)) BETWEEN ? AND ?', [$hour, $period->from->toDateString(), $period->to->toDateString()])
            ->selectRaw('initiative_id, SUM(flour_kg) AS kg')
            ->groupBy('initiative_id')
            ->toBase()
            ->get();

        $names = Initiative::query()->whereKey($baked->pluck('initiative_id')->filter()->all())->pluck('name', 'id');
        $sources = $baked
            ->sortBy(fn (object $source): string => $source->initiative_id === null ? '' : (string) $names[$source->initiative_id])
            ->map(fn (object $source): array => [
                'label' => $source->initiative_id === null ? 'طحين المخبز' : 'مبادرة: '.$names[$source->initiative_id],
                'kg' => bcadd((string) $source->kg, '0', 3),
            ])
            ->values()
            ->all();

        return [
            'came' => [
                'purchased' => $row['kinds']['purchased'] ?? '0.000',
                'deposited' => $row['kinds']['deposited'] ?? '0.000',
                'donated' => $row['kinds']['donated'] ?? '0.000',
            ],
            'baked' => $sources,
            'baked_total' => array_reduce($sources, fn (string $sum, array $source): string => bcadd($sum, $source['kg'], 3), '0.000'),
            'held' => $held,
        ];
    }

    /**
     * The counts decided in the period, each with the materials it found
     * short or over (actual − recorded at the moment of counting).
     *
     * @param  callable(string, int): ?string  $value
     * @return list<array{count: StockCount, differences: list<array{material: Material, difference: string, value: ?string}>}>
     */
    private function counts(ReportPeriod $period, callable $value): array
    {
        return StockCount::query()
            ->with(['decidedBy', 'items.material'])
            ->where('decided_at', '>=', $period->start())
            ->where('decided_at', '<', $period->end())
            ->orderBy('decided_at')
            ->get()
            ->map(fn (StockCount $count): array => [
                'count' => $count,
                'differences' => $count->items
                    ->filter(fn ($item): bool => $item->difference() !== null && bccomp((string) $item->difference(), '0', 3) !== 0)
                    ->map(fn ($item): array => [
                        'material' => $item->material,
                        'difference' => (string) $item->difference(),
                        'value' => $value((string) $item->difference(), $item->material_id),
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * What the store holds now is worth, at average cost. Flour counts the
     * bakery's own only, not what is held for customers and initiatives.
     *
     * @param  array<int, string>  $balances
     * @param  array<int, string>  $costs
     */
    private function stockValue(array $balances, array $costs, string $bakeryFlour): string
    {
        $flourId = Material::flour()->id;
        $total = '0';

        foreach ($balances as $materialId => $balance) {
            if (! isset($costs[$materialId])) {
                continue;
            }

            $quantity = $materialId === $flourId ? $bakeryFlour : $balance;

            if (bccomp($quantity, '0', 3) > 0) {
                $total = bcadd($total, bcmul($quantity, $costs[$materialId], 6), 6);
            }
        }

        return bcround($total, 2);
    }
}
