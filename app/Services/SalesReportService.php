<?php

namespace App\Services;

use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\Unit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What the bakery sold in a period, and the money that came in.
 *
 * Kept apart on purpose: an institution's invoice is a sale on its day,
 * though its money may come a month later; and money that came in may pay
 * an older invoice. So "sold" counts invoices by the day they were issued,
 * and "received" counts payments by the day they came.
 *
 * A cancelled invoice is never sold, whenever it was cancelled: it is
 * listed apart, on the day it was cancelled, with the money given back.
 */
class SalesReportService
{
    /** The kinds of sale, in the order they are shown. */
    public const array KINDS = [
        'direct' => 'بيع مباشر',
        'subsidized' => 'بيع مدعوم (مبادرات)',
        'institution' => 'طلبات المؤسسات',
        'flour_service' => 'خدمة الطحين',
    ];

    /**
     * @return array{
     *     kinds: list<array{key: string, label: string, count: int, kg: string, total: string}>,
     *     sold: array{count: int, kg: string, total: string},
     *     received: array{cash: string, transfers: list<array{name: string, amount: string}>, transfers_total: string, pending: string, pending_count: int, refunds_cash: string, refunds_transfer: string, net: string},
     *     discounts: array{count: int, total: string, by: list<array{name: string, count: int, total: string}>},
     *     cancelled: Collection<int, Invoice>,
     *     cancelled_total: string,
     *     daily: list<array{day: CarbonImmutable, count: int, kg: string, shop: string, institutions: string, total: string}>,
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $kinds = $this->kinds($period);
        $cancelled = Invoice::query()
            ->with(['cancelledBy', 'initiative'])
            ->where('status', InvoiceStatus::Cancelled)
            ->where('cancelled_at', '>=', $period->start())
            ->where('cancelled_at', '<', $period->end())
            ->orderBy('cancelled_at')
            ->get();

        return [
            'kinds' => $kinds,
            'sold' => [
                'count' => array_sum(array_column($kinds, 'count')),
                'kg' => array_reduce($kinds, fn (string $sum, array $kind): string => bcadd($sum, $kind['kg'], 3), '0.000'),
                'total' => array_reduce($kinds, fn (string $sum, array $kind): string => bcadd($sum, $kind['total'], 2), '0.00'),
            ],
            'received' => $this->received($period),
            'discounts' => $this->discounts($period),
            'cancelled' => $cancelled,
            'cancelled_total' => $cancelled->reduce(fn (string $sum, Invoice $invoice): string => bcadd($sum, $invoice->total, 2), '0.00'),
            'daily' => $period->isSingleDay() ? [] : $this->daily($period),
        ];
    }

    /**
     * @return list<array{key: string, label: string, count: int, kg: string, total: string}>
     */
    private function kinds(ReportPeriod $period): array
    {
        $kind = "CASE WHEN invoices.type = 'direct' AND invoices.initiative_id IS NOT NULL THEN 'subsidized' ELSE invoices.type END";

        $money = $this->sold($period)
            ->selectRaw("{$kind} AS kind, COUNT(*) AS invoices, SUM(invoices.total) AS total")
            ->groupByRaw($kind)
            ->toBase()
            ->get()
            ->keyBy('kind');

        $kg = $this->breadKg($period, $kind);

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => self::KINDS[$key],
            'count' => (int) ($money[$key]->invoices ?? 0),
            'kg' => $kg[$key] ?? '0.000',
            'total' => bcadd((string) ($money[$key]->total ?? '0'), '0', 2),
        ], array_keys(self::KINDS));
    }

    /**
     * @return array{cash: string, transfers: list<array{name: string, amount: string}>, transfers_total: string, pending: string, pending_count: int, refunds_cash: string, refunds_transfer: string, net: string}
     */
    private function received(ReportPeriod $period): array
    {
        $payments = fn (): Builder => Payment::query()
            ->where('received_at', '>=', $period->start())
            ->where('received_at', '<', $period->end());

        $sum = fn (Builder $query): string => bcadd((string) $query->sum('amount'), '0', 2);

        $in = fn (): Builder => $payments()->where('kind', PaymentKind::Payment);

        $transfers = $in()
            ->where('method', PaymentMethod::Transfer)
            ->where('status', PaymentStatus::Confirmed)
            ->leftJoin('transfer_methods', 'transfer_methods.id', '=', 'payments.transfer_method_id')
            ->selectRaw('transfer_methods.name AS name, SUM(payments.amount) AS amount')
            ->groupBy('transfer_methods.name')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['name' => (string) ($row->name ?? 'تحويل'), 'amount' => bcadd((string) $row->amount, '0', 2)])
            ->values()
            ->all();

        $cash = $sum($in()->where('method', PaymentMethod::Cash)->where('status', PaymentStatus::Confirmed));
        $transfersTotal = array_reduce($transfers, fn (string $total, array $row): string => bcadd($total, $row['amount'], 2), '0.00');
        $pending = $in()->where('method', PaymentMethod::Transfer)->where('status', PaymentStatus::Pending);
        $refundsCash = $sum($payments()->where('kind', PaymentKind::Refund)->where('method', PaymentMethod::Cash));
        $refundsTransfer = $sum($payments()->where('kind', PaymentKind::Refund)->where('method', PaymentMethod::Transfer));

        return [
            'cash' => $cash,
            'transfers' => $transfers,
            'transfers_total' => $transfersTotal,
            'pending' => $sum(clone $pending),
            'pending_count' => (clone $pending)->count(),
            'refunds_cash' => $refundsCash,
            'refunds_transfer' => $refundsTransfer,
            'net' => bcsub(bcadd($cash, $transfersTotal, 2), bcadd($refundsCash, $refundsTransfer, 2), 2),
        ];
    }

    /**
     * @return array{count: int, total: string, by: list<array{name: string, count: int, total: string}>}
     */
    private function discounts(ReportPeriod $period): array
    {
        $by = $this->sold($period)
            ->where('invoices.discount', '>', 0)
            ->join('users', 'users.id', '=', 'invoices.issued_by')
            ->selectRaw('users.name AS name, COUNT(*) AS invoices, SUM(invoices.discount) AS total')
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('total')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['name' => (string) $row->name, 'count' => (int) $row->invoices, 'total' => bcadd((string) $row->total, '0', 2)])
            ->values()
            ->all();

        return [
            'count' => array_sum(array_column($by, 'count')),
            'total' => array_reduce($by, fn (string $sum, array $row): string => bcadd($sum, $row['total'], 2), '0.00'),
            'by' => $by,
        ];
    }

    /**
     * One line for every day of the period, a day without sales included:
     * the shop's sales apart from the institutions' deliveries, which come
     * in a few large invoices on their days, and both together.
     *
     * @return list<array{day: CarbonImmutable, count: int, kg: string, shop: string, institutions: string, total: string}>
     */
    private function daily(ReportPeriod $period): array
    {
        $day = $this->workDayOf('invoices.issued_at');
        $institution = "invoices.type = '".InvoiceType::Institution->value."'";

        $money = $this->sold($period)
            ->selectRaw("{$day} AS day, COUNT(*) AS invoices, SUM(invoices.total) AS total, SUM(CASE WHEN {$institution} THEN invoices.total ELSE 0 END) AS institutions")
            ->groupByRaw($day)
            ->toBase()
            ->get()
            ->keyBy('day');

        $kg = $this->breadKg($period, $day);

        return array_map(function ($date) use ($money, $kg): array {
            $key = $date->toDateString();

            $total = bcadd((string) ($money[$key]->total ?? '0'), '0', 2);
            $institutions = bcadd((string) ($money[$key]->institutions ?? '0'), '0', 2);

            return [
                'day' => $date,
                'count' => (int) ($money[$key]->invoices ?? 0),
                'kg' => $kg[$key] ?? '0.000',
                'shop' => bcsub($total, $institutions, 2),
                'institutions' => $institutions,
                'total' => $total,
            ];
        }, $period->eachDay());
    }

    /**
     * The bread on the invoices sold, by a grouping: what was weighed
     * on the product lines, and for the flour service the bread its
     * customers' flour makes (its line may count bags, not kilograms).
     *
     * @return array<string, string> kilograms keyed by the group
     */
    private function breadKg(ReportPeriod $period, string $group): array
    {
        $weighed = $this->sold($period)
            ->join('invoice_items', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->where('invoice_items.kind', InvoiceItemKind::Product)
            ->where('invoice_items.unit', Unit::Kilogram)
            ->selectRaw("{$group} AS grp, SUM(invoice_items.quantity) AS kg")
            ->groupByRaw($group)
            ->toBase()
            ->pluck('kg', 'grp');

        $baked = $this->sold($period)
            ->where('invoices.type', InvoiceType::FlourService)
            ->join('flour_deposits', 'flour_deposits.invoice_id', '=', 'invoices.id')
            ->selectRaw("{$group} AS grp, SUM(flour_deposits.bread_kg_entitled) AS kg")
            ->groupByRaw($group)
            ->toBase()
            ->pluck('kg', 'grp');

        $kg = [];

        foreach ([$weighed, $baked] as $rows) {
            foreach ($rows as $key => $value) {
                $kg[(string) $key] = bcadd($kg[(string) $key] ?? '0', (string) $value, 3);
            }
        }

        return $kg;
    }

    /**
     * The invoices that count as sold in the period: issued in it, and not
     * cancelled.
     *
     * @return Builder<Invoice>
     */
    private function sold(ReportPeriod $period): Builder
    {
        return Invoice::query()
            ->where('invoices.status', '!=', InvoiceStatus::Cancelled)
            ->where('invoices.issued_at', '>=', $period->start())
            ->where('invoices.issued_at', '<', $period->end());
    }

    /**
     * The working day of a stored moment, in SQL: moments are stored in the
     * bakery's own time, so taking the start hour off gives its date.
     */
    private function workDayOf(string $column): string
    {
        return 'DATE(DATE_SUB('.$column.', INTERVAL '.WorkDay::startHour().' HOUR))';
    }
}
