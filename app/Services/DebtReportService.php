<?php

namespace App\Services;

use App\Enums\CustomerType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ReportPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Who owes the bakery, who the bakery owes, and for how long.
 *
 * Debts are read as they stand now: an institution's debt on a past day
 * would mean rebuilding which payment went to which invoice, and its
 * statement already gives that. The period only covers what was bought
 * from each supplier and paid to them.
 *
 * An institution's debt is aged from each invoice's due date: not due yet,
 * then late 1–30, 31–60, 61–90 and over 90 days. On its due date an invoice
 * is not late yet, as on the statement. Credit and transfers still waiting
 * are shown beside the debt, never taken off it: an institution may owe
 * for one invoice while holding money paid ahead for an order.
 *
 * Purchases have no due date, so a supplier's debt is aged from the day of
 * its oldest unpaid purchase.
 *
 * Archived institutions and suppliers stay while money is owed either way.
 */
class DebtReportService
{
    /** The ageing buckets: label, and the days late each covers (inclusive). */
    public const array BUCKETS = [
        'current' => ['label' => 'لم تستحق بعد', 'from' => null, 'to' => 0],
        'late_30' => ['label' => 'متأخرة 1–30 يوماً', 'from' => 1, 'to' => 30],
        'late_60' => ['label' => '31–60 يوماً', 'from' => 31, 'to' => 60],
        'late_90' => ['label' => '61–90 يوماً', 'from' => 61, 'to' => 90],
        'late_more' => ['label' => 'أكثر من 90 يوماً', 'from' => 91, 'to' => null],
    ];

    public function __construct(private readonly PaymentService $payments) {}

    /**
     * @return array{
     *     institutions: list<array{customer: Customer, owed: string, buckets: array<string, string>, overdue: string, overdue_invoices: int, oldest_due: ?Carbon, days_late: ?int, credit: string, reserved: string, waiting: string}>,
     *     institution_totals: array{owed: string, overdue: string, buckets: array<string, string>, credit: string, waiting: string},
     *     suppliers: list<array{supplier: Supplier, owed: string, oldest: ?Carbon, days: ?int, bought: string, paid: string, refunded: string}>,
     *     supplier_totals: array{owed: string, bought: string, paid: string, refunded: string},
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $institutions = $this->institutions();
        $suppliers = $this->suppliers($period);

        $sum = fn (array $rows, string $key): string => array_reduce($rows, fn (string $total, array $row): string => bcadd($total, $row[$key], 2), '0.00');
        $buckets = [];

        foreach (array_keys(self::BUCKETS) as $bucket) {
            $buckets[$bucket] = array_reduce($institutions, fn (string $total, array $row): string => bcadd($total, $row['buckets'][$bucket], 2), '0.00');
        }

        return [
            'institutions' => $institutions,
            'institution_totals' => [
                'owed' => $sum($institutions, 'owed'),
                'overdue' => $sum($institutions, 'overdue'),
                'buckets' => $buckets,
                'credit' => $sum($institutions, 'credit'),
                'waiting' => $sum($institutions, 'waiting'),
            ],
            'suppliers' => $suppliers,
            'supplier_totals' => [
                'owed' => $sum($suppliers, 'owed'),
                'bought' => $sum($suppliers, 'bought'),
                'paid' => $sum($suppliers, 'paid'),
                'refunded' => $sum($suppliers, 'refunded'),
            ],
        ];
    }

    /**
     * Each institution owing, holding credit, or with transfers waiting:
     * the latest-paying first, then the most owed.
     *
     * @return list<array{customer: Customer, owed: string, buckets: array<string, string>, overdue: string, overdue_invoices: int, oldest_due: ?Carbon, days_late: ?int, credit: string, reserved: string, waiting: string}>
     */
    private function institutions(): array
    {
        $today = today()->toDateString();
        $late = 'DATEDIFF(?, due_date)';
        $columns = ['customer_id', 'SUM(total - paid) AS owed', 'SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END) AS overdue_invoices', 'MIN(CASE WHEN due_date < ? THEN due_date END) AS oldest_due'];
        $bindings = [$today, $today];

        foreach (self::BUCKETS as $key => $bucket) {
            if ($bucket['from'] === null) {
                $columns[] = "SUM(CASE WHEN due_date IS NULL OR due_date >= ? THEN total - paid ELSE 0 END) AS {$key}";
                $bindings[] = $today;

                continue;
            }

            $condition = "{$late} >= ?".($bucket['to'] === null ? '' : " AND {$late} <= ?");
            $columns[] = "SUM(CASE WHEN due_date IS NOT NULL AND {$condition} THEN total - paid ELSE 0 END) AS {$key}";
            array_push($bindings, $today, $bucket['from'], ...($bucket['to'] === null ? [] : [$today, $bucket['to']]));
        }

        $debts = Invoice::query()
            ->where('type', InvoiceType::Institution)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->selectRaw(implode(', ', $columns), $bindings)
            ->groupBy('customer_id')
            ->toBase()
            ->get()
            ->keyBy('customer_id');

        $waiting = Payment::query()
            ->whereNotNull('customer_id')
            ->where('kind', PaymentKind::Payment)
            ->where('status', PaymentStatus::Pending)
            ->selectRaw('customer_id, SUM(amount) AS total')
            ->groupBy('customer_id')
            ->toBase()
            ->pluck('total', 'customer_id');

        // Credit is worked out per institution (allocations and refunds per
        // payment); a bakery has tens of institutions, not thousands.
        $withPayments = Payment::query()
            ->where('kind', PaymentKind::Payment)
            ->where('status', PaymentStatus::Confirmed)
            ->whereNotNull('customer_id')
            ->distinct()
            ->pluck('customer_id');

        $ids = $debts->keys()->merge($waiting->keys())->merge($withPayments)->unique();
        $money = fn ($value): string => bcadd((string) ($value ?? '0'), '0', 2);

        return Customer::query()
            ->whereKey($ids->all())
            ->where('type', CustomerType::Institution)
            ->orderBy('name')
            ->get()
            ->map(function (Customer $customer) use ($debts, $waiting, $money, $today): array {
                $debt = $debts[$customer->id] ?? null;
                $credit = $this->payments->credit($customer);
                $buckets = [];

                foreach (array_keys(self::BUCKETS) as $bucket) {
                    $buckets[$bucket] = $money($debt?->{$bucket});
                }

                $oldest = $debt?->oldest_due === null ? null : Carbon::parse($debt->oldest_due);

                return [
                    'customer' => $customer,
                    'owed' => $money($debt?->owed),
                    'buckets' => $buckets,
                    'overdue' => bcsub($money($debt?->owed), $buckets['current'], 2),
                    'overdue_invoices' => (int) ($debt->overdue_invoices ?? 0),
                    'oldest_due' => $oldest,
                    'days_late' => $oldest === null ? null : (int) $oldest->diffInDays(Carbon::parse($today)),
                    'credit' => $credit['available'],
                    'reserved' => $credit['reserved'],
                    'waiting' => $money($waiting[$customer->id] ?? null),
                ];
            })
            ->filter(fn (array $row): bool => bccomp($row['owed'], '0', 2) > 0 || bccomp($row['credit'], '0', 2) > 0 || bccomp($row['waiting'], '0', 2) > 0)
            ->sort(function (array $one, array $other): int {
                $late = ($other['days_late'] ?? -1) <=> ($one['days_late'] ?? -1);

                return $late !== 0 ? $late : bccomp($other['owed'], $one['owed'], 2);
            })
            ->values()
            ->all();
    }

    /**
     * Each supplier owed now or dealt with in the period: the most owed first.
     *
     * @return list<array{supplier: Supplier, owed: string, oldest: ?Carbon, days: ?int, bought: string, paid: string, refunded: string}>
     */
    private function suppliers(ReportPeriod $period): array
    {
        $owed = Purchase::query()
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->selectRaw('supplier_id, SUM(total - paid) AS owed, MIN(purchased_on) AS oldest')
            ->groupBy('supplier_id')
            ->toBase()
            ->get()
            ->keyBy('supplier_id');

        $bought = Purchase::query()
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->whereBetween('purchased_on', [$period->from->toDateString(), $period->to->toDateString()])
            ->selectRaw('supplier_id, SUM(total) AS total')
            ->groupBy('supplier_id')
            ->toBase()
            ->pluck('total', 'supplier_id');

        $within = fn (string $table, string $column) => DB::table($table)
            ->where($column, '>=', $period->start())
            ->where($column, '<', $period->end())
            ->selectRaw('supplier_id, SUM(amount) AS total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');
        $paid = $within('supplier_payments', 'paid_at');
        $refunded = $within('supplier_refunds', 'received_at');

        $ids = $owed->keys()->merge($bought->keys())->merge($paid->keys())->merge($refunded->keys())->unique();
        $money = fn ($value): string => bcadd((string) ($value ?? '0'), '0', 2);
        $today = today();

        return Supplier::query()
            ->whereKey($ids->all())
            ->orderBy('name')
            ->get()
            ->map(function (Supplier $supplier) use ($owed, $bought, $paid, $refunded, $money, $today): array {
                $debt = $owed[$supplier->id] ?? null;
                $oldest = $debt === null ? null : Carbon::parse($debt->oldest);

                return [
                    'supplier' => $supplier,
                    'owed' => $money($debt?->owed),
                    'oldest' => $oldest,
                    'days' => $oldest === null ? null : (int) $oldest->diffInDays($today),
                    'bought' => $money($bought[$supplier->id] ?? null),
                    'paid' => $money($paid[$supplier->id] ?? null),
                    'refunded' => $money($refunded[$supplier->id] ?? null),
                ];
            })
            ->sort(fn (array $one, array $other): int => bccomp($other['owed'], $one['owed'], 2))
            ->values()
            ->all();
    }
}
