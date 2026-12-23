@php
    use App\Services\DebtReportService;
    use App\Support\Money;

    $owedToUs = $report['institution_totals'];
    $weOwe = $report['supplier_totals'];
    $netAmount = bcsub($owedToUs['owed'], $weOwe['owed'], 2);
    $net = bccomp($netAmount, '0', 2);
    $late = fn (int $days): string => match (true) {
        $days === 1 => 'يوم واحد',
        $days === 2 => 'يومين',
        $days <= 10 => $days.' أيام',
        default => $days.' يوماً',
    };
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.debts" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        الديون كما هي الآن ({{ today()->translatedFormat('j F Y') }}). الرصيد الدائن والتحويلات بانتظار التأكيد تُعرض بجانب الدين ولا تُطرح منه.
    </p>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">على المؤسسات</p>
            <x-money :amount="$owedToUs['owed']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">منها متأخر</p>
            <x-money :amount="$owedToUs['overdue']" :class="'text-xl font-bold'.(bccomp($owedToUs['overdue'], '0', 2) > 0 ? ' text-danger-ink' : '')" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">للموردين علينا</p>
            <x-money :amount="$weOwe['owed']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">{{ $net < 0 ? 'الصافي علينا' : 'الصافي لنا' }}</p>
            <x-money :amount="ltrim($netAmount, '-')" class="text-xl font-bold" />
        </div>
    </div>

    <section class="flex flex-col gap-3" aria-labelledby="institutions">
        <h2 id="institutions" class="text-lg font-bold">ديون المؤسسات</h2>

        <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
            @foreach (DebtReportService::BUCKETS as $key => $bucket)
                <div @class(['rounded-lg border px-3 py-2', 'border-line bg-surface' => $key === 'current' || bccomp($owedToUs['buckets'][$key], '0', 2) === 0, 'border-danger/40 bg-danger-soft' => $key !== 'current' && bccomp($owedToUs['buckets'][$key], '0', 2) > 0])>
                    <dt class="text-sm text-ink-muted">{{ $bucket['label'] }}</dt>
                    <dd class="font-bold"><x-money :amount="$owedToUs['buckets'][$key]" /></dd>
                </div>
            @endforeach
        </dl>

        @if ($report['institutions'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا ديون على المؤسسات ولا أرصدة لها.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">المؤسسة</th>
                        <th scope="col">الدين</th>
                        <th scope="col">متأخر</th>
                        <th scope="col">رصيد دائن</th>
                        <th scope="col">بانتظار التأكيد</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['institutions'] as $row)
                        <tr wire:key="institution-{{ $row['customer']->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('institutions.statement', $row['customer']) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $row['customer']->name }}</a>
                                        @unless ($row['customer']->is_active)
                                            <x-badge tone="neutral">مؤرشفة</x-badge>
                                        @endunless
                                    </span>
                                    @if ($row['days_late'] !== null)
                                        <span class="text-sm font-medium text-danger-ink">
                                            {{ match (true) { $row['overdue_invoices'] === 1 => 'فاتورة متأخرة', $row['overdue_invoices'] === 2 => 'فاتورتان متأخرتان', $row['overdue_invoices'] <= 10 => $row['overdue_invoices'].' فواتير متأخرة', default => $row['overdue_invoices'].' فاتورة متأخرة' } }}، أقدمها منذ {{ $late($row['days_late']) }}
                                        </span>
                                    @endif
                                </span>
                            </td>
                            <td data-label="الدين"><x-money :amount="$row['owed']" /></td>
                            <td data-label="متأخر" @class(['font-bold text-danger-ink' => bccomp($row['overdue'], '0', 2) > 0])><x-money :amount="$row['overdue']" /></td>
                            <td data-label="رصيد دائن">
                                @if (bccomp($row['credit'], '0', 2) > 0)
                                    <x-money :amount="$row['credit']" />
                                    @if (bccomp($row['reserved'], '0', 2) > 0)
                                        <span class="block text-sm text-ink-muted">منها <x-money :amount="$row['reserved']" /> لطلبات</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="بانتظار التأكيد">
                                @if (bccomp($row['waiting'], '0', 2) > 0)
                                    <x-money :amount="$row['waiting']" />
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="suppliers">
        <h2 id="suppliers" class="text-lg font-bold">المستحق للموردين</h2>
        <p class="text-ink-muted">المستحق كما هو الآن، وعمره من يوم أقدم مشترى لم يُسدَّد (المشتريات بلا تاريخ استحقاق). أما المشتريات والمدفوع فللفترة المختارة:</p>

        <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.debts.print', ['from' => $from, 'to' => $to])" />

        @if ($report['suppliers'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا مستحق لمورد، ولا مشتريات أو دفعات في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">المورد</th>
                        <th scope="col">المستحق الآن</th>
                        <th scope="col">مشتريات الفترة</th>
                        <th scope="col">المدفوع في الفترة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['suppliers'] as $row)
                        <tr wire:key="supplier-{{ $row['supplier']->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('suppliers.show', $row['supplier']) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $row['supplier']->name }}</a>
                                        @unless ($row['supplier']->is_active)
                                            <x-badge tone="neutral">مؤرشف</x-badge>
                                        @endunless
                                    </span>
                                    @if ($row['days'] !== null)
                                        <span class="text-sm font-normal text-ink-muted">
                                            أقدم مشترى لم يُسدَّد {{ $row['days'] === 0 ? 'اليوم' : 'منذ '.$late($row['days']) }}
                                        </span>
                                    @endif
                                </span>
                            </td>
                            <td data-label="المستحق الآن" @class(['font-bold' => bccomp($row['owed'], '0', 2) > 0])><x-money :amount="$row['owed']" /></td>
                            <td data-label="مشتريات الفترة"><x-money :amount="$row['bought']" /></td>
                            <td data-label="المدفوع في الفترة">
                                <x-money :amount="$row['paid']" />
                                @if (bccomp($row['refunded'], '0', 2) > 0)
                                    <span class="block text-sm text-ink-muted">واسترددنا {{ Money::display($row['refunded']) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>
</div>
