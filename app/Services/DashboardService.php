<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The day at a glance, for the home page of whoever sees the bakery's
 * figures. The full owner's dashboard and reports come in phase 9.
 */
class DashboardService
{
    /**
     * @return array{sales_count: int, sales_total: string, cash: string, transfers: string, discounts_count: int, discounts_total: string, cancelled_count: int}
     */
    public function today(): array
    {
        $day = [today()->startOfDay(), today()->endOfDay()];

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
     * @param  Builder<Model>  $query
     */
    private function sum($query, string $column = 'amount'): string
    {
        return bcadd((string) $query->sum($column), '0', 2);
    }
}
