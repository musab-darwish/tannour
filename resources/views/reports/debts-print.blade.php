@php
    use App\Services\DebtReportService;
    use App\Support\Money;

    // Printed documents say "شيكل".
    $amount = fn (string $value): string => Money::format($value).' شيكل';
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

<x-print-sheet :title="'تقرير الديون، '.today()->translatedFormat('j F Y')" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير الديون</h1>
        <p>كما هي في {{ today()->translatedFormat('j F Y') }}؛ ومشتريات الموردين ودفعاتهم في {{ $period->label() }}</p>
    </x-slot>

    <dl class="figures">
        <div><dt>على المؤسسات</dt><dd>{{ $amount($owedToUs['owed']) }}</dd></div>
        <div><dt>منها متأخر</dt><dd>{{ $amount($owedToUs['overdue']) }}</dd></div>
        <div><dt>للموردين علينا</dt><dd>{{ $amount($weOwe['owed']) }}</dd></div>
        <div><dt>{{ $net < 0 ? 'الصافي علينا' : 'الصافي لنا' }}</dt><dd>{{ $amount(ltrim($netAmount, '-')) }}</dd></div>
    </dl>

    <section>
        <h2>ديون المؤسسات</h2>
        <table>
            <thead>
                <tr>@foreach (DebtReportService::BUCKETS as $bucket)<th>{{ $bucket['label'] }}</th>@endforeach</tr>
            </thead>
            <tbody>
                <tr>@foreach (array_keys(DebtReportService::BUCKETS) as $key)<td>{{ $amount($owedToUs['buckets'][$key]) }}</td>@endforeach</tr>
            </tbody>
        </table>

        @if ($report['institutions'] !== [])
            <table>
                <thead>
                    <tr><th>المؤسسة</th><th>الدين</th><th>متأخر</th><th>رصيد دائن</th><th>بانتظار التأكيد</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['institutions'] as $row)
                        <tr>
                            <td>
                                {{ $row['customer']->name }}@unless ($row['customer']->is_active) (مؤرشفة)@endunless
                                @if ($row['days_late'] !== null)
                                    <br><span class="muted">أقدم متأخرة منذ {{ $late($row['days_late']) }}</span>
                                @endif
                            </td>
                            <td>{{ $amount($row['owed']) }}</td>
                            <td>{{ $amount($row['overdue']) }}</td>
                            <td>{{ bccomp($row['credit'], '0', 2) > 0 ? $amount($row['credit']) : '—' }}</td>
                            <td>{{ bccomp($row['waiting'], '0', 2) > 0 ? $amount($row['waiting']) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section>
        <h2>المستحق للموردين</h2>
        @if ($report['suppliers'] === [])
            <p>لا مستحق لمورد، ولا مشتريات أو دفعات في الفترة.</p>
        @else
            <table>
                <thead>
                    <tr><th>المورد</th><th>المستحق الآن</th><th>مشتريات الفترة</th><th>المدفوع في الفترة</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['suppliers'] as $row)
                        <tr>
                            <td>
                                {{ $row['supplier']->name }}@unless ($row['supplier']->is_active) (مؤرشف)@endunless
                                @if ($row['days'] !== null && $row['days'] > 0)
                                    <br><span class="muted">أقدم مشترى لم يُسدَّد منذ {{ $late($row['days']) }}</span>
                                @endif
                            </td>
                            <td>{{ $amount($row['owed']) }}</td>
                            <td>{{ $amount($row['bought']) }}</td>
                            <td>{{ $amount($row['paid']) }}@if (bccomp($row['refunded'], '0', 2) > 0)<br><span class="muted">واسترددنا {{ $amount($row['refunded']) }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <footer class="muted">
        الديون كما هي يوم الطباعة. أعمار دين المؤسسة من تاريخ استحقاق كل فاتورة، وعمر دين المورد من يوم أقدم مشترى لم يُسدَّد. الرصيد الدائن والتحويلات بانتظار التأكيد لا تُطرح من الدين.
    </footer>
</x-print-sheet>
