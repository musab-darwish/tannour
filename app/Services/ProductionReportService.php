<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Enums\Unit;
use App\Livewire\ProductCounts\Index as BreadCounts;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What the bakery baked in a period, and what it lost.
 *
 * Three losses kept apart, because each has its own cause and its own
 * person: what the oven spoiled (recorded with the batch), what is missing
 * from the expected bread beyond that (the unexplained), and what spoiled
 * on the shelf after baking (recorded at the daily bread count). The
 * counts' differences are summed apart too, short and over: a shortage
 * one day and an excess the next are two problems, not none.
 *
 * Batches waiting for confirmation count, as on the production day
 * screen; rejected and cancelled ones gave their stock back and do not.
 */
class ProductionReportService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @return array{
     *     products: list<array{name: string, batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string}>,
     *     totals: array{batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string},
     *     losses: array{oven: string, unexplained: string, shelf: string, total: string, percent: ?string},
     *     sources: list<array{name: string, flour: string, bread: string}>,
     *     statuses: array<string, int>,
     *     quality: array<string, int>,
     *     materials: list<array{name: string, unit: Unit, quantity: string}>,
     *     counts: Collection<int, ProductCount>,
     *     counted: array{count: int, short: string, over: string, shelf: string, over_limit: int, limit: string},
     *     daily: list<array{day: CarbonImmutable, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string, shelf: string, difference: ?string, opened: bool}>,
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $products = $this->products($period);
        $totals = $this->totals($products);
        $counts = ProductCount::query()
            ->with(['product', 'countedBy'])
            ->whereBetween('work_day', [$period->from->toDateString(), $period->to->toDateString()])
            ->orderBy('work_day')
            ->orderBy('counted_at')
            ->get();
        $counted = $this->counted($counts);
        $shelf = $counted['shelf'];
        $total = bcadd(bcadd($totals['waste'], $totals['loss'], 3), $shelf, 3);

        return [
            'products' => $products,
            'totals' => $totals,
            'losses' => [
                'oven' => $totals['waste'],
                'unexplained' => $totals['loss'],
                'shelf' => $shelf,
                'total' => $total,
                'percent' => $this->percent($total, $totals['expected']),
            ],
            'sources' => $this->sources($period),
            'statuses' => $this->statuses($period),
            'quality' => $this->quality($period),
            'materials' => $this->materials($period),
            'counts' => $counts,
            'counted' => $counted,
            'daily' => $period->isSingleDay() ? [] : $this->daily($period, $counts),
        ];
    }

    /**
     * Each bread's batches: what went in, what came out.
     *
     * @return list<array{name: string, batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string}>
     */
    private function products(ReportPeriod $period): array
    {
        return $this->baked($period)
            ->join('products', 'products.id', '=', 'production_batches.product_id')
            ->selectRaw('products.name AS name, '.$this->sums())
            ->groupBy('products.id', 'products.name')
            ->orderBy('products.id')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => $this->line((string) $row->name, $row))
            ->values()
            ->all();
    }

    /**
     * @param  list<array{name: string, batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string}>  $products
     * @return array{batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string}
     */
    private function totals(array $products): array
    {
        $sum = fn (string $field): string => array_reduce($products, fn (string $total, array $line): string => bcadd($total, $line[$field], 3), '0.000');
        $expected = $sum('expected');
        $loss = $sum('loss');

        return [
            'batches' => array_sum(array_column($products, 'batches')),
            'flour' => $sum('flour'),
            'expected' => $expected,
            'bread' => $sum('bread'),
            'waste' => $sum('waste'),
            'loss' => $loss,
            'loss_percent' => $this->percent($loss, $expected),
        ];
    }

    /**
     * Whose flour was baked: the bakery's own, and each initiative's.
     *
     * @return list<array{name: string, flour: string, bread: string}>
     */
    private function sources(ReportPeriod $period): array
    {
        return $this->baked($period)
            ->leftJoin('initiatives', 'initiatives.id', '=', 'production_batches.initiative_id')
            ->selectRaw('initiatives.name AS name, SUM(production_batches.flour_kg) AS flour, SUM(production_batches.bread_kg) AS bread')
            ->groupBy('production_batches.initiative_id', 'initiatives.name')
            ->orderByRaw('production_batches.initiative_id IS NOT NULL, initiatives.name')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'name' => $row->name === null ? 'طحين المخبز' : 'مبادرة: '.$row->name,
                'flour' => bcadd((string) $row->flour, '0', 3),
                'bread' => bcadd((string) $row->bread, '0', 3),
            ])
            ->values()
            ->all();
    }

    /**
     * How many batches of the period stand at each status, all of them.
     *
     * @return array<string, int> keyed by status
     */
    private function statuses(ReportPeriod $period): array
    {
        $found = $this->inPeriod(ProductionBatch::query(), $period)
            ->selectRaw('status, COUNT(*) AS batches')
            ->groupBy('status')
            ->toBase()
            ->pluck('batches', 'status');

        return collect(ProductionBatchStatus::cases())
            ->mapWithKeys(fn (ProductionBatchStatus $status): array => [$status->value => (int) ($found[$status->value] ?? 0)])
            ->all();
    }

    /**
     * The monitor's rating of the confirmed batches.
     *
     * @return array<string, int> keyed by rating
     */
    private function quality(ReportPeriod $period): array
    {
        $found = $this->inPeriod(ProductionBatch::query(), $period)
            ->where('status', ProductionBatchStatus::Verified)
            ->whereNotNull('quality')
            ->selectRaw('quality, COUNT(*) AS batches')
            ->groupBy('quality')
            ->toBase()
            ->pluck('batches', 'quality');

        return collect(QualityRating::cases())
            ->mapWithKeys(fn (QualityRating $rating): array => [$rating->value => (int) ($found[$rating->value] ?? 0)])
            ->all();
    }

    /**
     * The other materials the batches used, flour apart.
     *
     * @return list<array{name: string, unit: Unit, quantity: string}>
     */
    private function materials(ReportPeriod $period): array
    {
        return $this->baked($period)
            ->join('production_batch_materials', 'production_batch_materials.production_batch_id', '=', 'production_batches.id')
            ->join('materials', 'materials.id', '=', 'production_batch_materials.material_id')
            ->selectRaw('materials.name AS name, materials.unit AS unit, SUM(production_batch_materials.quantity) AS quantity')
            ->groupBy('materials.id', 'materials.name', 'materials.unit')
            ->orderBy('materials.name')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'name' => (string) $row->name,
                'unit' => Unit::from((string) $row->unit),
                'quantity' => bcadd((string) $row->quantity, '0', 3),
            ])
            ->values()
            ->all();
    }

    /**
     * The daily bread counts summed: what was short and what was over
     * kept apart, the shelf's spoiled bread, and how many went past the
     * limit (the one set now, as the counts screen shows it). An opening
     * count compares nothing.
     *
     * @param  Collection<int, ProductCount>  $counts
     * @return array{count: int, short: string, over: string, shelf: string, over_limit: int, limit: string}
     */
    private function counted(Collection $counts): array
    {
        $limit = (string) $this->settings->get(SettingKey::MaxBreadCountDifferenceKg);
        $compared = $counts->reject(fn (ProductCount $count): bool => $count->is_opening);
        $sum = fn (Collection $rows, string $field): string => $rows->reduce(fn (string $total, ProductCount $count): string => bcadd($total, $count->{$field}, 3), '0.000');

        return [
            'count' => $compared->count(),
            'short' => ltrim($sum($compared->filter(fn (ProductCount $count): bool => bccomp($count->difference_kg, '0', 3) < 0), 'difference_kg'), '-'),
            'over' => $sum($compared->filter(fn (ProductCount $count): bool => bccomp($count->difference_kg, '0', 3) > 0), 'difference_kg'),
            'shelf' => $sum($compared, 'waste_kg'),
            'over_limit' => $compared->filter(fn (ProductCount $count): bool => BreadCounts::overLimit($count->difference_kg, $limit))->count(),
            'limit' => $limit,
        ];
    }

    /**
     * One line for every day of the period, a day without baking included.
     *
     * @param  Collection<int, ProductCount>  $counts
     * @return list<array{day: CarbonImmutable, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string, shelf: string, difference: ?string, opened: bool}>
     */
    private function daily(ReportPeriod $period, Collection $counts): array
    {
        $day = 'DATE(DATE_SUB(production_batches.produced_at, INTERVAL '.WorkDay::startHour().' HOUR))';

        $baked = $this->baked($period)
            ->selectRaw("{$day} AS day, ".$this->sums())
            ->groupByRaw($day)
            ->toBase()
            ->get()
            ->keyBy('day');

        $countedOn = $counts->reject(fn (ProductCount $count): bool => $count->is_opening)
            ->groupBy(fn (ProductCount $count): string => $count->work_day->toDateString());
        $openedOn = $counts->filter(fn (ProductCount $count): bool => $count->is_opening)
            ->map(fn (ProductCount $count): string => $count->work_day->toDateString())
            ->all();

        return array_map(function (CarbonImmutable $date) use ($baked, $countedOn, $openedOn): array {
            $key = $date->toDateString();
            $line = $this->line('', $baked[$key] ?? null);
            $counts = $countedOn->get($key, collect());

            return [
                'day' => $date,
                'expected' => $line['expected'],
                'bread' => $line['bread'],
                'waste' => $line['waste'],
                'loss' => $line['loss'],
                'loss_percent' => $line['loss_percent'],
                'shelf' => $counts->reduce(fn (string $total, ProductCount $count): string => bcadd($total, $count->waste_kg, 3), '0.000'),
                'difference' => $counts->isEmpty() ? null : $counts->reduce(fn (string $total, ProductCount $count): string => bcadd($total, $count->difference_kg, 3), '0.000'),
                'opened' => in_array($key, $openedOn, true),
            ];
        }, $period->eachDay());
    }

    /**
     * The sums of a group of batches, in SQL. The expected bread is rounded
     * per batch, as each batch shows it.
     */
    private function sums(): string
    {
        return 'COUNT(*) AS batches, SUM(production_batches.flour_kg) AS flour, '
            .'SUM(ROUND(production_batches.flour_kg * production_batches.bread_ratio, 3)) AS expected, '
            .'SUM(production_batches.bread_kg) AS bread, SUM(production_batches.waste_kg) AS waste';
    }

    /**
     * @return array{name: string, batches: int, flour: string, expected: string, bread: string, waste: string, loss: string, loss_percent: ?string}
     */
    private function line(string $name, ?object $row): array
    {
        $value = fn (string $field): string => bcadd((string) ($row->{$field} ?? '0'), '0', 3);
        $expected = $value('expected');
        $loss = bcsub(bcsub($expected, $value('bread'), 3), $value('waste'), 3);

        return [
            'name' => $name,
            'batches' => (int) ($row->batches ?? 0),
            'flour' => $value('flour'),
            'expected' => $expected,
            'bread' => $value('bread'),
            'waste' => $value('waste'),
            'loss' => $loss,
            'loss_percent' => $this->percent($loss, $expected),
        ];
    }

    /** A part of a whole as a percent to one place, or null when there is no whole. */
    private function percent(string $part, string $whole): ?string
    {
        return bccomp($whole, '0', 3) > 0 ? bcround(bcmul(bcdiv($part, $whole, 8), '100', 8), 1) : null;
    }

    /**
     * The batches that count: baked in the period, waiting or confirmed.
     *
     * @return Builder<ProductionBatch>
     */
    private function baked(ReportPeriod $period): Builder
    {
        return $this->inPeriod(ProductionBatch::query(), $period)
            ->whereIn('production_batches.status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified]);
    }

    /**
     * @param  Builder<ProductionBatch>  $query
     * @return Builder<ProductionBatch>
     */
    private function inPeriod(Builder $query, ReportPeriod $period): Builder
    {
        return $query
            ->where('production_batches.produced_at', '>=', $period->start())
            ->where('production_batches.produced_at', '<', $period->end());
    }
}
