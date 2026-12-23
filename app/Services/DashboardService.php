<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ProductionBatchStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The day at a glance, for the home page of whoever sees the bakery's
 * figures: the owner's dashboard. "Today" is the working day, as in the
 * reports: bread baked before dawn belongs to the day it is sold.
 */
class DashboardService
{
    public function __construct(private readonly ShiftService $shifts) {}

    /**
     * @return array{sales_count: int, sales_total: string, cash: string, transfers: string, discounts_count: int, discounts_total: string, cancelled_count: int, bread: string, waste: string, waste_percent: ?string, pending_batches: int}
     */
    public function today(): array
    {
        $today = WorkDay::today();
        $day = [WorkDay::start($today), WorkDay::end($today)->subMicrosecond()];

        $sales = Invoice::query()->whereBetween('issued_at', $day)->where('status', '!=', InvoiceStatus::Cancelled);

        $received = fn (PaymentMethod $method): string => bcsub(
            $this->sum(Payment::query()->whereBetween('received_at', $day)->where('method', $method)->where('kind', PaymentKind::Payment)->where('status', PaymentStatus::Confirmed)),
            $this->sum(Payment::query()->whereBetween('received_at', $day)->where('method', $method)->where('kind', PaymentKind::Refund)),
            2,
        );

        return [
            'sales_count' => (clone $sales)->count(),
            'sales_total' => $this->sum(clone $sales, 'total'),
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
    private function sum(Builder $query, string $column = 'amount'): string
    {
        return bcadd((string) $query->sum($column), '0', 2);
    }
}
