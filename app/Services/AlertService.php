<?php

namespace App\Services;

use App\Enums\FlourDepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\SettingKey;
use App\Livewire\ProductCounts\Index as BreadCounts;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\User;
use App\Support\Arabic;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What needs someone's attention now, worked out when asked and never
 * stored: an alert is gone as soon as what caused it is put right.
 *
 * Each alert goes to whoever can open the screen that puts it right, and
 * says it in one line: how many, how much, and a link. The serious ones
 * (money or stock gone missing, debts overdue) come first, then what is
 * waiting on someone, then what is only good to know.
 */
class AlertService
{
    private const array TONES = ['danger' => 0, 'warning' => 1, 'neutral' => 2];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly StockService $stock,
        private readonly DashboardService $dashboard,
        private readonly ProductCountService $counts,
    ) {}

    /**
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    public function for(User $user): array
    {
        $gate = Gate::forUser($user);
        $reports = $user->can(Permission::ViewReports->value);

        $alerts = [
            ...($gate->allows('viewAny', Material::class) ? $this->stock() : []),
            ...($reports ? $this->overdue() : []),
            ...($reports ? $this->shiftShortages() : []),
            ...($reports ? $this->breadCounts() : []),
            ...($user->can(Permission::VerifyProduction->value) ? $this->pendingBatches() : []),
            ...($user->can(Permission::ConfirmTransfers->value) ? $this->pendingTransfers() : []),
            ...($gate->allows('viewAny', FlourDeposit::class) ? $this->deposits() : []),
            ...($gate->allows('viewAny', Order::class) ? $this->ordersTomorrow() : []),
            ...($reports && $user->can(Permission::ViewProfit->value) ? $this->costRise($user) : []),
        ];

        // A stable sort: within a tone, the order above.
        usort($alerts, fn (array $a, array $b): int => self::TONES[$a['tone']] <=> self::TONES[$b['tone']]);

        return $alerts;
    }

    /**
     * Materials below their minimum, and any balance below zero: stock
     * can't be negative, so something was recorded wrong.
     *
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    private function stock(): array
    {
        $balances = $this->stock->balances();
        $materials = Material::query()->where('is_active', true)->orderBy('name')->get();
        $alerts = [];

        $negative = $materials->filter(fn (Material $material): bool => bccomp($balances[$material->id] ?? '0', '0', 3) < 0);

        if ($negative->isNotEmpty()) {
            $alerts[] = $this->alert('negative_stock', 'danger', 'رصيد مخزون تحت الصفر', $negative->pluck('name')->implode('، ').'. غالباً شراء لم يُسجَّل، أو كمية كُتبت خطأ.', route('materials.index'));
        }

        $low = $materials->filter(fn (Material $material): bool => bccomp($balances[$material->id] ?? '0', '0', 3) >= 0 && $material->isLow($balances[$material->id] ?? '0'));

        if ($low->isNotEmpty()) {
            $alerts[] = $this->alert('low_stock', 'danger', 'مخزون تحت الحد الأدنى', $low->pluck('name')->implode('، '), route('materials.index'));
        }

        return $alerts;
    }

    /** @return list<array{key: string, tone: string, title: string, detail: string, url: string}> */
    private function overdue(): array
    {
        $overdue = Invoice::query()
            ->where('type', InvoiceType::Institution)
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
            ->where('due_date', '<', today()->toDateString())
            ->selectRaw('COUNT(*) AS invoices, COUNT(DISTINCT customer_id) AS institutions, SUM(total - paid) AS owed')
            ->toBase()
            ->first();

        $invoices = (int) ($overdue->invoices ?? 0);

        if ($invoices === 0) {
            return [];
        }

        $institutions = (int) $overdue->institutions;
        $to = $institutions === 1 ? 'لمؤسسة واحدة' : ($institutions === 2 ? 'لمؤسستين' : 'لـ '.Arabic::count($institutions, '', '', 'مؤسسات', 'مؤسسة'));

        return [$this->alert(
            'overdue_invoices',
            'danger',
            'فواتير مؤسسات متأخرة',
            Arabic::count($invoices, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة').' '.$to.'، '.Money::display(bcadd((string) $overdue->owed, '0', 2)),
            route('reports.debts'),
        )];
    }

    /**
     * Shifts closed yesterday or today short by more than the setting (zero:
     * any shortage). By when the closing was recorded: an end written by
     * hand for an earlier day must not keep its shortage quiet.
     *
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    private function shiftShortages(): array
    {
        $limit = (string) $this->settings->get(SettingKey::ShiftShortageAlert);
        $yesterday = WorkDay::today()->subDay();

        $short = Shift::query()
            ->with('user')
            ->whereNotNull('closed_at')
            ->where('updated_at', '>=', WorkDay::start($yesterday))
            ->where('difference', '<', 0)
            ->whereRaw('-difference > ?', [$limit])
            ->orderBy('difference')
            ->get();

        if ($short->isEmpty()) {
            return [];
        }

        $total = $short->reduce(fn (string $sum, Shift $shift): string => bcadd($sum, ltrim($shift->closingDifference(), '-'), 2), '0.00');
        $largest = $short->first();
        $detail = Arabic::count($short->count(), 'وردية واحدة', 'ورديتان', 'ورديات', 'وردية').' أمس واليوم بعجز '.Money::display($total);

        if ($short->count() > 1) {
            $detail .= '، أكبره '.Money::display(ltrim($largest->closingDifference(), '-')).' في وردية '.$largest->user->name;
        } else {
            $detail .= ' في وردية '.$largest->user->name;
        }

        return [$this->alert('shift_shortage', 'danger', 'عجز في إغلاق الورديات', $detail, route('reports.shifts', [
            ...$this->yesterdayToToday(),
            // The report lists a shift on the day it opened, which may be earlier.
            'from' => WorkDay::of($short->min('opened_at'))->min($yesterday)->toDateString(),
        ]))];
    }

    /** @return list<array{key: string, tone: string, title: string, detail: string, url: string}> */
    private function breadCounts(): array
    {
        $limit = (string) $this->settings->get(SettingKey::MaxBreadCountDifferenceKg);
        $today = WorkDay::today();

        $over = ProductCount::query()
            ->where('is_opening', false)
            ->whereBetween('work_day', [$today->subDay()->toDateString(), $today->toDateString()])
            ->get()
            ->filter(fn (ProductCount $count): bool => BreadCounts::overLimit($count->difference_kg, $limit));

        if ($over->isEmpty()) {
            return [];
        }

        // A count stays as it was saved; but paper-book bread entered after
        // it may account for its difference (ProductCountService::enteredAfter()).
        $explained = $over->groupBy('product_id')
            ->flatMap(function (Collection $counts): array {
                $late = $this->counts->enteredAfter(Product::query()->findOrFail($counts->first()->product_id), $counts);

                return $counts->filter(fn (ProductCount $count): bool => isset($late[$count->id]))
                    ->map(fn (ProductCount $count): string => bcadd($count->difference_kg, $late[$count->id], 3))
                    ->all();
            })
            ->filter(fn (string $difference): bool => ! BreadCounts::overLimit($difference, $limit))
            ->count();

        $detail = Arabic::count($over->count(), 'مطابقة واحدة', 'مطابقتان', 'مطابقات', 'مطابقة').' أمس واليوم بفرق أكبر من '.Numbers::ltr(Numbers::trimDecimal($limit)).' كغ';

        if ($explained > 0) {
            $detail .= $explained === $over->count()
                ? ($explained === 1 ? '، يفسّرها' : '، يفسّرها كلها').' خبز من الدفتر أُدخل بعد العدّ'
                : '، '.match ($explained) {
                    1 => 'واحدة',
                    2 => 'اثنتان',
                    default => (string) $explained,
                }.' منها يفسّرها خبز من الدفتر أُدخل بعد العدّ';
        }

        return [$this->alert(
            'bread_count',
            $explained === $over->count() ? 'warning' : 'danger',
            'فرق في مطابقة الخبز فوق الحد',
            $detail,
            route('reports.production', $this->yesterdayToToday()),
        )];
    }

    /**
     * Batches still waiting from an earlier working day: today's are
     * waiting as they should.
     *
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    private function pendingBatches(): array
    {
        $waiting = ProductionBatch::query()
            ->where('status', ProductionBatchStatus::Pending)
            ->where('produced_at', '<', WorkDay::start(WorkDay::today()))
            ->selectRaw('COUNT(*) AS batches, MIN(produced_at) AS oldest')
            ->toBase()
            ->first();

        $batches = (int) ($waiting->batches ?? 0);

        if ($batches === 0) {
            return [];
        }

        return [$this->alert(
            'pending_batches',
            'warning',
            'دفعات إنتاج لم يؤكدها المراقب',
            Arabic::count($batches, 'دفعة واحدة', 'دفعتان', 'دفعات', 'دفعة').' من أيام سابقة، '.($batches === 1 ? '' : 'أقدمها ').'منذ '.$this->daysSince(WorkDay::of(Carbon::parse((string) $waiting->oldest))),
            route('production.verify'),
        )];
    }

    /** @return list<array{key: string, tone: string, title: string, detail: string, url: string}> */
    private function pendingTransfers(): array
    {
        $waiting = Payment::query()
            ->where('kind', PaymentKind::Payment)
            ->where('status', PaymentStatus::Pending)
            ->selectRaw('COUNT(*) AS transfers, SUM(amount) AS total, MIN(received_at) AS oldest')
            ->toBase()
            ->first();

        $transfers = (int) ($waiting->transfers ?? 0);

        if ($transfers === 0) {
            return [];
        }

        $oldest = WorkDay::of(Carbon::parse((string) $waiting->oldest));
        $since = match (true) {
            $oldest->equalTo(WorkDay::today()) => $transfers === 1 ? 'من اليوم' : 'كلها من اليوم',
            default => ($transfers === 1 ? '' : 'أقدمها ').'منذ '.$this->daysSince($oldest),
        };

        return [$this->alert(
            'pending_transfers',
            'warning',
            'تحويلات بانتظار التأكيد',
            Arabic::count($transfers, 'تحويل واحد', 'تحويلان', 'تحويلات', 'تحويلاً').' بـ '.Money::display(bcadd((string) $waiting->total, '0', 2)).'، '.$since,
            route('transfers.pending'),
        )];
    }

    /**
     * Receipts close to running out, and receipts no one has taken bread
     * from in a long time.
     *
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    private function deposits(): array
    {
        $minimum = (string) $this->settings->get(SettingKey::MinDepositBalanceKg);
        $staleDays = (int) $this->settings->get(SettingKey::StaleDepositDays);
        $alerts = [];

        $low = FlourDeposit::query()
            ->where('status', FlourDepositStatus::Active)
            ->where('bread_kg_remaining', '>', 0)
            ->where('bread_kg_remaining', '<', $minimum)
            ->count();

        if ($low > 0) {
            $alerts[] = $this->alert(
                'deposits_low',
                'warning',
                'إيداعات طحين قاربت على الانتهاء',
                Arabic::count($low, 'إيصال واحد', 'إيصالان', 'إيصالات', 'إيصالاً').' بقي '.$this->pronoun($low, 'فيه', 'فيهما', 'فيها').' أقل من '.Numbers::ltr(Numbers::trimDecimal($minimum)).' كغ خبز',
                route('flour.deposits'),
            );
        }

        $stale = FlourDeposit::query()->stale($staleDays)->count();

        if ($stale > 0) {
            $alerts[] = $this->alert(
                'deposits_stale',
                'neutral',
                'إيداعات طحين راكدة',
                Arabic::count($stale, 'إيصال واحد', 'إيصالان', 'إيصالات', 'إيصالاً').' لم يُسحب '.$this->pronoun($stale, 'منه', 'منهما', 'منها').' خبز منذ '.$this->days($staleDays).' أو أكثر',
                route('flour.deposits', ['stale' => 1]),
            );
        }

        return $alerts;
    }

    /** @return list<array{key: string, tone: string, title: string, detail: string, url: string}> */
    private function ordersTomorrow(): array
    {
        $tomorrow = WorkDay::today()->addDay();

        $orders = Order::query()
            ->whereIn('status', OrderStatus::open())
            ->where('deliver_at', '>=', WorkDay::start($tomorrow))
            ->where('deliver_at', '<', WorkDay::end($tomorrow))
            ->selectRaw('COUNT(*) AS orders, SUM(weight_kg) AS kg')
            ->toBase()
            ->first();

        $count = (int) ($orders->orders ?? 0);

        if ($count === 0) {
            return [];
        }

        return [$this->alert(
            'orders_tomorrow',
            'neutral',
            'طلبات مؤسسات موعدها غداً',
            Arabic::count($count, 'طلب واحد', 'طلبان', 'طلبات', 'طلباً').' بـ '.Numbers::ltr(Numbers::trimDecimal(bcadd((string) $orders->kg, '0', 3))).' كغ',
            route('orders.index'),
        )];
    }

    /**
     * The cost of a kilo last month against the month before. Whole months:
     * rent and wages are spent once a month, so shorter periods swing.
     *
     * @return list<array{key: string, tone: string, title: string, detail: string, url: string}>
     */
    private function costRise(User $user): array
    {
        // The same months the dashboard's chart shows, kept for the day.
        [$before, $last] = array_slice($this->dashboard->costByMonth($user), -2);
        $now = $last['cost'];
        $then = $before['cost'];

        if ($now === null || $then === null || bccomp($then, '0', 4) <= 0) {
            return [];
        }

        $rise = bcmul(bcdiv(bcsub($now, $then, 4), $then, 8), '100', 8);

        if (bccomp($rise, (string) $this->settings->get(SettingKey::CostRiseAlertPercent), 8) <= 0) {
            return [];
        }

        return [$this->alert(
            'cost_rise',
            'warning',
            'ارتفعت تكلفة الكيلو',
            Money::display(bcround($now, 2)).' في '.$last['label'].' مقابل '.Money::display(bcround($then, 2)).' في الشهر قبله، بزيادة '.Numbers::ltr(bcround($rise, 1).'%'),
            route('reports.cost', ['from' => $last['from'], 'to' => $last['to']]),
        )];
    }

    /** @return array{from: string, to: string} */
    private function yesterdayToToday(): array
    {
        $today = WorkDay::today();

        return ['from' => $today->subDay()->toDateString(), 'to' => $today->toDateString()];
    }

    /** "in it", "in both", "in them": the word that follows the count. */
    private function pronoun(int $count, string $one, string $two, string $more): string
    {
        return match ($count) {
            1 => $one,
            2 => $two,
            default => $more,
        };
    }

    private function days(int $days): string
    {
        return Arabic::count($days, 'يوم واحد', 'يومين', 'أيام', 'يوماً');
    }

    private function daysSince(CarbonInterface $day): string
    {
        $days = (int) $day->diffInDays(WorkDay::today());

        return $days <= 1 ? 'أمس' : $this->days($days);
    }

    /** @return array{key: string, tone: string, title: string, detail: string, url: string} */
    private function alert(string $key, string $tone, string $title, string $detail, string $url): array
    {
        return ['key' => $key, 'tone' => $tone, 'title' => $title, 'detail' => $detail, 'url' => $url];
    }
}
