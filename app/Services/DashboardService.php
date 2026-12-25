<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The day at a glance, for the home page of whoever sees the bakery's
 * figures: the owner's dashboard. "Today" is the working day, as in the
 * reports: bread baked before dawn belongs to the day it is sold.
 */
class DashboardService
{
    public function __construct(
        private readonly ShiftService $shifts,
        private readonly CostReportService $cost,
    ) {}

    /**
     * The sales of each of the last working days, today last (and still
     * going). A day with no sale is there with nothing. Cancelled
     * invoices are never sold, as in the sales report.
     *
     * The shop's sales (the counter, the subsidised bread, the flour
     * service) apart from the institutions' deliveries: these come in a
     * few large invoices on the days they are delivered, paid later, and
     * would hide the shop's own day behind them.
     *
     * @return list<array{day: CarbonImmutable, count: int, total: string, institutions: string, today: bool}>
     */
    public function salesByDay(int $days = 30): array
    {
        $today = WorkDay::today();
        $first = $today->subDays($days - 1);
        $workDay = 'DATE(DATE_SUB(issued_at, INTERVAL '.WorkDay::startHour().' HOUR))';
        $institution = "type = '".InvoiceType::Institution->value."'";

        $sold = Invoice::query()
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->where('issued_at', '>=', WorkDay::start($first))
            ->where('issued_at', '<', WorkDay::end($today))
            ->selectRaw("{$workDay} AS day, SUM(NOT ({$institution})) AS invoices, SUM(CASE WHEN {$institution} THEN 0 ELSE total END) AS total, SUM(CASE WHEN {$institution} THEN total ELSE 0 END) AS institutions")
            ->groupByRaw($workDay)
            ->toBase()
            ->get()
            ->keyBy('day');

        return array_map(function (int $offset) use ($first, $sold, $today): array {
            $day = $first->addDays($offset);
            $row = $sold[$day->toDateString()] ?? null;

            return [
                'day' => $day,
                'count' => (int) ($row->invoices ?? 0),
                'total' => bcadd((string) ($row->total ?? '0'), '0', 2),
                'institutions' => bcadd((string) ($row->institutions ?? '0'), '0', 2),
                'today' => $day->equalTo($today),
            ];
        }, range(0, $days - 1));
    }

    /**
     * The cost of a kilo against its selling price, for each of the last
     * whole months, the latest last. A month with no bread has neither.
     *
     * Each month is a whole cost report, so the months are kept until the
     * next working day starts: a correction to a past month shows the day
     * after, which a trend can bear.
     *
     * @return list<array{from: string, to: string, label: string, cost: ?string, price: ?string}>
     */
    public function costByMonth(User $by, int $months = 6): array
    {
        Gate::forUser($by)->authorize(Permission::ViewProfit->value);
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $today = WorkDay::today();

        return Cache::remember("dashboard.cost-by-month.{$today->toDateString()}.{$months}", WorkDay::end($today), function () use ($by, $months, $today): array {
            $latest = $today->startOfMonth()->subMonthNoOverflow();

            return array_map(function (int $back) use ($by, $latest): array {
                $month = $latest->subMonthsNoOverflow($back);
                $report = $this->cost->report($by, ReportPeriod::between($month, $month->endOfMonth()));

                return [
                    'from' => $month->toDateString(),
                    'to' => $month->endOfMonth()->toDateString(),
                    'label' => $month->translatedFormat('F Y'),
                    'cost' => $report['per_kilo'],
                    'price' => $report['price']['price'],
                ];
            }, range($months - 1, 0));
        });
    }

    /**
     * Today's figures. The shop's sales apart from the institutions'
     * deliveries, as in the chart; a discount is only ever given at the
     * counter. on_credit is what institutions still owe of today's
     * deliveries: delivered now, paid later, so not in a drawer.
     *
     * @return array{shop_count: int, shop_total: string, institution_count: int, institution_total: string, on_credit: string, cash: string, transfers: string, discounts_count: int, discounts_total: string, cancelled_count: int, bread: string, waste: string, waste_percent: ?string, pending_batches: int}
     */
    public function today(): array
    {
        $today = WorkDay::today();
        $day = [WorkDay::start($today), WorkDay::end($today)->subMicrosecond()];

        $sales = Invoice::query()->whereBetween('issued_at', $day)->where('status', '!=', InvoiceStatus::Cancelled);
        $shop = (clone $sales)->where('type', '!=', InvoiceType::Institution);
        $institutions = (clone $sales)->where('type', InvoiceType::Institution);

        $received = fn (PaymentMethod $method): string => bcsub(
            $this->sum(Payment::query()->whereBetween('received_at', $day)->where('method', $method)->where('kind', PaymentKind::Payment)->where('status', PaymentStatus::Confirmed)),
            $this->sum(Payment::query()->whereBetween('received_at', $day)->where('method', $method)->where('kind', PaymentKind::Refund)),
            2,
        );

        return [
            'shop_count' => (clone $shop)->count(),
            'shop_total' => $this->sum(clone $shop, 'total'),
            'institution_count' => (clone $institutions)->count(),
            'institution_total' => $this->sum(clone $institutions, 'total'),
            'on_credit' => $this->sum(clone $institutions, DB::raw('total - paid')),
            'cash' => $received(PaymentMethod::Cash),
            'transfers' => $received(PaymentMethod::Transfer),
            'discounts_count' => (clone $sales)->where('discount', '>', 0)->count(),
            'discounts_total' => $this->sum((clone $sales)->where('discount', '>', 0), 'discount'),
            'cancelled_count' => Invoice::query()->whereBetween('cancelled_at', $day)->count(),
            ...$this->baked($day),
        ];
    }

    /**
     * The good bread baked today, the oven's waste against what the flour
     * should have given, and the batches still waiting for the monitor.
     *
     * @param  array{0: \DateTimeInterface, 1: \DateTimeInterface}  $day
     * @return array{bread: string, waste: string, waste_percent: ?string, pending_batches: int}
     */
    private function baked(array $day): array
    {
        $batches = ProductionBatch::query()
            ->whereBetween('produced_at', $day)
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified])
            ->selectRaw('SUM(bread_kg) AS bread, SUM(waste_kg) AS waste, SUM(flour_kg * bread_ratio) AS expected, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending', [ProductionBatchStatus::Pending->value])
            ->toBase()
            ->first();

        $waste = bcadd((string) ($batches->waste ?? '0'), '0', 3);
        $expected = (string) ($batches->expected ?? '0');

        return [
            'bread' => bcadd((string) ($batches->bread ?? '0'), '0', 3),
            'waste' => $waste,
            'waste_percent' => bccomp($expected, '0', 3) > 0 ? bcround(bcmul(bcdiv($waste, $expected, 8), '100', 8), 1) : null,
            'pending_batches' => (int) ($batches->pending ?? 0),
        ];
    }

    /**
     * The cash the open drawers should hold right now.
     *
     * @param  Collection<int, Shift>  $openShifts
     */
    public function inDrawers(Collection $openShifts): string
    {
        return $openShifts->reduce(fn (string $sum, Shift $shift): string => bcadd($sum, $this->shifts->expectedCash($shift), 2), '0.00');
    }

    /**
     * What institutions owe now, and how much of it is past its due date.
     *
     * @return array{owed: string, overdue: string}
     */
    public function debts(): array
    {
        $debts = Invoice::query()
            ->where('type', InvoiceType::Institution)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->selectRaw('SUM(total - paid) AS owed, SUM(CASE WHEN due_date < ? THEN total - paid ELSE 0 END) AS overdue', [today()->toDateString()])
            ->toBase()
            ->first();

        return [
            'owed' => bcadd((string) ($debts->owed ?? '0'), '0', 2),
            'overdue' => bcadd((string) ($debts->overdue ?? '0'), '0', 2),
        ];
    }

    /**
     * Every open shift, oldest first: one left from an earlier day shows
     * at the top.
     *
     * @return Collection<int, Shift>
     */
    public function openShifts(): Collection
    {
        return Shift::query()->open()->with('user')->oldest('opened_at')->get();
    }

    /**
     * @param  Builder<Invoice>|Builder<Payment>  $query
     */
    private function sum(Builder $query, string|Expression $column = 'amount'): string
    {
        return bcadd((string) $query->sum($column), '0', 2);
    }
}
