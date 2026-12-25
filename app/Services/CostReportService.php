<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Models\Expense;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What a kilo of the bakery's bread cost over a period, what it sold for,
 * and the period's estimated profit.
 *
 * Not all the bread baked is the bakery's: customers' bread is baked from
 * their own flour, and initiatives' from donated flour. So the cost is in
 * two parts:
 *
 * - flour: the bakery's own flour baked (the batches not an initiative's,
 *   less the flour behind the bread customers took in the period), at its
 *   average cost, over the bakery's own bread;
 * - shared: the other materials the batches used, at their average cost,
 *   and the period's expenses (payroll included, an initiative's money
 *   not), over all the good bread, since fuel, hands and yeast serve it
 *   all.
 *
 * Cost follows what was baked, not what was bought. Materials are valued
 * at their current weighted average cost; one never bought has no cost
 * known and counts as nothing, named in a warning. Expenses follow the
 * day they were spent. Losses (spoiled stock, count differences) are a
 * line of their own in the period's account, never in the cost of a kilo:
 * that says what normal baking costs; losses say what went missing.
 */
class CostReportService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly SalesReportService $sales,
    ) {}

    /**
     * @return array{
     *     bread: array{all: string, bakery: string, initiatives: string, customers: string},
     *     flour: array{bakery_kg: string, cost_per_kg: ?string, cost: string, per_kilo: ?string},
     *     shared: array{materials: list<array{name: string, quantity: string, unit: string, cost: ?string, value: string}>, materials_cost: string, expenses: list<array{name: string, amount: string}>, expenses_total: string, total: string, per_kilo: ?string},
     *     per_kilo: ?string,
     *     prices: list<array{key: string, label: string, kg: string, total: string, price: ?string, margin: ?string, margin_percent: ?string}>,
     *     price: array{kg: string, total: string, price: ?string, margin: ?string, margin_percent: ?string},
     *     account: array{bread_sales: string, flour_service: string, revenue: string, flour: string, materials: string, expenses: string, damaged: string, count_short: string, profit: string},
     *     unknown_costs: list<string>,
     *     whole_months: bool,
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewProfit->value);

        $costs = $this->stock->averageCosts();
        $flour = Material::flour();
        $unknown = [];

        // The bread: all of it, the initiatives', and what customers took.
        $batches = $this->baked($period)
            ->selectRaw('initiative_id IS NULL AS bakery, SUM(flour_kg) AS flour, SUM(bread_kg) AS bread')
            ->groupByRaw('initiative_id IS NULL')
            ->toBase()
            ->get()
            ->keyBy('bakery');

        $bakeryBatchBread = $this->kg($batches[1]->bread ?? null);
        $bakeryBatchFlour = $this->kg($batches[1]->flour ?? null);
        $initiativeBread = $this->kg($batches[0]->bread ?? null);
        [$customerBread, $customerFlour] = $this->customers($period);

        $allBread = bcadd($bakeryBatchBread, $initiativeBread, 3);
        $bakeryBread = $this->atLeastZero(bcsub($bakeryBatchBread, $customerBread, 3));
        $bakeryFlour = $this->atLeastZero(bcsub($bakeryBatchFlour, $customerFlour, 3));

        // Flour: the bakery's own, at its average cost.
        $flourCost = $costs[$flour->id] ?? null;

        if ($flourCost === null && bccomp($bakeryFlour, '0', 3) > 0) {
            $unknown[] = $flour->name;
        }

        $flourValue = $flourCost === null ? '0.00' : $this->money(bcmul($bakeryFlour, $flourCost, 6));

        // Shared: the other materials the batches used, and the expenses.
        $materials = $this->baked($period)
            ->join('production_batch_materials', 'production_batch_materials.production_batch_id', '=', 'production_batches.id')
            ->join('materials', 'materials.id', '=', 'production_batch_materials.material_id')
            ->where('materials.id', '!=', $flour->id)
            ->selectRaw('materials.id AS id, materials.name AS name, materials.unit AS unit, SUM(production_batch_materials.quantity) AS quantity')
            ->groupBy('materials.id', 'materials.name', 'materials.unit')
            ->orderBy('materials.name')
            ->toBase()
            ->get()
            ->map(function (object $row) use ($costs, &$unknown): array {
                $cost = $costs[(int) $row->id] ?? null;

                if ($cost === null) {
                    $unknown[] = (string) $row->name;
                }

                $quantity = $this->kg($row->quantity);

                return [
                    'name' => (string) $row->name,
                    'quantity' => $quantity,
                    'unit' => Unit::from((string) $row->unit)->symbol(),
                    'cost' => $cost,
                    'value' => $cost === null ? '0.00' : $this->money(bcmul($quantity, $cost, 6)),
                ];
            })
            ->values()
            ->all();

        $materialsCost = array_reduce($materials, fn (string $sum, array $row): string => bcadd($sum, $row['value'], 2), '0.00');

        $expenses = Expense::query()
            ->standing()
            ->whereNull('expenses.initiative_id')
            ->whereBetween('spent_on', [$period->from->toDateString(), $period->to->toDateString()])
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->selectRaw('expense_categories.name AS name, SUM(expenses.amount) AS amount')
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['name' => (string) $row->name, 'amount' => $this->money($row->amount)])
            ->values()
            ->all();

        $expensesTotal = array_reduce($expenses, fn (string $sum, array $row): string => bcadd($sum, $row['amount'], 2), '0.00');
        $shared = bcadd($materialsCost, $expensesTotal, 2);

        $flourPerKilo = $this->per($flourValue, $bakeryBread);
        $sharedPerKilo = $this->per($shared, $allBread);
        $perKilo = $flourPerKilo === null || $sharedPerKilo === null ? null : bcadd($flourPerKilo, $sharedPerKilo, 4);

        // What it sold for.
        $sold = collect($this->sales->report($by, $period)['kinds'])->keyBy('key');
        // Subsidized bread is baked from an initiative's flour: its cost is
        // the shared part alone.
        $priced = fn (string $key, string $label, string $kg, string $total): array => [
            'key' => $key,
            'label' => $label,
            'kg' => $kg,
            'total' => $total,
            ...$this->margin($kg, $total, $key === 'subsidized' ? $sharedPerKilo : $perKilo),
        ];
        $prices = array_map(
            fn (string $key): array => $priced($key, SalesReportService::KINDS[$key], $sold[$key]['kg'], $sold[$key]['total']),
            ['direct', 'institution', 'subsidized'],
        );
        $breadKg = array_reduce($prices, fn (string $sum, array $row): string => bcadd($sum, $row['kg'], 3), '0.000');
        $breadSales = array_reduce($prices, fn (string $sum, array $row): string => bcadd($sum, $row['total'], 2), '0.00');

        // Losses: spoiled stock, and what the counts found, at average cost.
        [$damaged, $countShort] = $this->losses($period, $costs);

        $flourService = $sold['flour_service']['total'];
        $revenue = bcadd($breadSales, $flourService, 2);
        $profit = bcsub(bcsub(bcsub(bcsub(bcsub($revenue, $flourValue, 2), $materialsCost, 2), $expensesTotal, 2), $damaged, 2), $countShort, 2);

        return [
            'bread' => ['all' => $allBread, 'bakery' => $bakeryBread, 'initiatives' => $initiativeBread, 'customers' => $customerBread],
            'flour' => ['bakery_kg' => $bakeryFlour, 'cost_per_kg' => $flourCost, 'cost' => $flourValue, 'per_kilo' => $flourPerKilo],
            'shared' => [
                'materials' => $materials,
                'materials_cost' => $materialsCost,
                'expenses' => $expenses,
                'expenses_total' => $expensesTotal,
                'total' => $shared,
                'per_kilo' => $sharedPerKilo,
            ],
            'per_kilo' => $perKilo,
            'prices' => $prices,
            'price' => ['kg' => $breadKg, 'total' => $breadSales, ...$this->margin($breadKg, $breadSales, $perKilo)],
            'account' => [
                'bread_sales' => $breadSales,
                'flour_service' => $flourService,
                'revenue' => $revenue,
                'flour' => $flourValue,
                'materials' => $materialsCost,
                'expenses' => $expensesTotal,
                'damaged' => $damaged,
                'count_short' => $countShort,
                'profit' => $profit,
            ],
            'unknown_costs' => array_values(array_unique($unknown)),
            'whole_months' => $period->isWholeMonths(),
        ];
    }

    /**
     * The batches that count: baked in the period, waiting or confirmed.
     *
     * @return Builder<ProductionBatch>
     */
    private function baked(ReportPeriod $period): Builder
    {
        return ProductionBatch::query()
            ->where('production_batches.produced_at', '>=', $period->start())
            ->where('production_batches.produced_at', '<', $period->end())
            ->whereIn('production_batches.status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified]);
    }

    /**
     * The bread customers took in the period from their flour (corrections
     * of a wrong withdrawal taken off), and the flour behind it: each kilo
     * of bread ÷ the ratio of the deposit it came from.
     *
     * @return array{0: string, 1: string}
     */
    private function customers(ReportPeriod $period): array
    {
        $within = fn (string $table) => DB::table($table)
            ->where("{$table}.created_at", '>=', $period->start())
            ->where("{$table}.created_at", '<', $period->end());

        $taken = $within('flour_withdrawals')
            ->join('flour_deposits', 'flour_deposits.id', '=', 'flour_withdrawals.flour_deposit_id')
            ->selectRaw('SUM(flour_withdrawals.bread_kg) AS bread, SUM(flour_withdrawals.bread_kg / flour_deposits.bread_ratio) AS flour')
            ->first();

        $returned = $within('flour_withdrawal_reversals')
            ->join('flour_withdrawals', 'flour_withdrawals.id', '=', 'flour_withdrawal_reversals.flour_withdrawal_id')
            ->join('flour_deposits', 'flour_deposits.id', '=', 'flour_withdrawals.flour_deposit_id')
            ->selectRaw('SUM(flour_withdrawal_reversals.bread_kg) AS bread, SUM(flour_withdrawal_reversals.bread_kg / flour_deposits.bread_ratio) AS flour')
            ->first();

        return [
            $this->atLeastZero(bcsub($this->kg($taken->bread ?? null), $this->kg($returned->bread ?? null), 3)),
            $this->atLeastZero(bcsub($this->kg($taken->flour ?? null), $this->kg($returned->flour ?? null), 3)),
        ];
    }

    /**
     * Spoiled stock taken out by hand, and what counts found short, valued
     * at average cost. A count's excess is not a gain: the first count
     * brings in the opening balances as one.
     *
     * @param  array<int, string>  $costs
     * @return array{0: string, 1: string}
     */
    private function losses(ReportPeriod $period, array $costs): array
    {
        $moves = StockMovement::query()
            ->where('created_at', '>=', $period->start())
            ->where('created_at', '<', $period->end())
            ->whereIn('type', [StockMovementType::Damage, StockMovementType::StockCount])
            ->selectRaw('material_id, type, SUM(CASE WHEN direction = ? THEN quantity ELSE -quantity END) AS net', [StockDirection::In->value])
            ->groupBy('material_id', 'type')
            ->toBase()
            ->get();

        $damaged = '0';
        $counted = '0';

        foreach ($moves as $move) {
            $cost = $costs[(int) $move->material_id] ?? '0';
            $value = bcmul((string) $move->net, $cost, 6);

            if ($move->type === StockMovementType::Damage->value) {
                $damaged = bcsub($damaged, $value, 6);
            } elseif (bccomp($value, '0', 6) < 0) {
                $counted = bcsub($counted, $value, 6);
            }
        }

        return [$this->money($damaged), $this->money($counted)];
    }

    /**
     * A selling price per kilo against the cost of a kilo.
     *
     * @return array{price: ?string, margin: ?string, margin_percent: ?string}
     */
    private function margin(string $kg, string $total, ?string $perKilo): array
    {
        $price = $this->per($total, $kg);

        if ($price === null || $perKilo === null) {
            return ['price' => $price, 'margin' => null, 'margin_percent' => null];
        }

        $margin = bcsub($price, $perKilo, 4);

        return [
            'price' => $price,
            'margin' => $margin,
            'margin_percent' => bccomp($price, '0', 4) > 0 ? bcround(bcmul(bcdiv($margin, $price, 8), '100', 8), 1) : null,
        ];
    }

    /** An amount per kilo, to four places, or null with no kilos. */
    private function per(string $amount, string $kg): ?string
    {
        return bccomp($kg, '0', 3) > 0 ? bcround(bcdiv($amount, $kg, 8), 4) : null;
    }

    private function kg(mixed $value): string
    {
        return bcround((string) ($value ?? '0'), 3);
    }

    private function money(mixed $value): string
    {
        return bcround((string) ($value ?? '0'), 2);
    }

    private function atLeastZero(string $kg): string
    {
        return bccomp($kg, '0', 3) < 0 ? '0.000' : $kg;
    }
}
