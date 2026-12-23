@php
    use App\Services\StockReportService;
    use App\Support\Money;
    use App\Support\Numbers;

    // Printed documents say "شيكل".
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $flour = $report['flour'];
    $qty = fn (string $quantity, $material): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' '.$material->unit->symbol();
    $signed = fn (string $quantity, $material): string => Numbers::ltr((bccomp($quantity, '0', 3) > 0 ? '+' : '').Numbers::trimDecimal($quantity)).' '.$material->unit->symbol();
    $kg = fn (string $quantity): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' كغ';
@endphp

<x-print-sheet :title="'تقرير المخزون، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير المخزون</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
    </x-slot>

    @if ($report['negative'] !== [])
        <p><strong>رصيد سالب الآن:</strong>
            @foreach ($report['negative'] as $line){{ $line['material']->name }} ({{ $qty($line['balance'], $line['material']) }}){{ $loop->last ? '.' : '، ' }}@endforeach
        </p>
    @endif

    <section>
        <h2>الطحين</h2>
        <table>
            <thead>
                <tr><th>دخل في الفترة</th><th>خُبز في الفترة</th><th>في المخزن الآن</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td>
                        اشتراه المخبز: {{ $kg($flour['came']['purchased']) }}<br>
                        طحين الزبائن: {{ $kg($flour['came']['deposited']) }}<br>
                        تبرعات المبادرات: {{ $kg($flour['came']['donated']) }}
                    </td>
                    <td>
                        @forelse ($flour['baked'] as $source){{ $source['label'] }}: {{ $kg($source['kg']) }}<br>@empty لا إنتاج @endforelse
                        @if (count($flour['baked']) > 1)<strong>المجموع: {{ $kg($flour['baked_total']) }}</strong>@endif
                    </td>
                    <td>
                        إجمالي الطحين: {{ $kg($flour['held']['in_store']) }}<br>
                        ناقص أرصدة الزبائن: {{ $kg($flour['held']['owed']) }}<br>
                        ناقص المبادرات: {{ $kg($flour['held']['initiatives']) }}<br>
                        <strong>طحين المخبز: {{ $kg($flour['held']['bakery']) }}</strong>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>

    <section>
        <h2>حركة المواد</h2>
        @if ($report['value'] !== null)
            <p>قيمة المخزون الآن: {{ $amount($report['value']) }} (الطحين: طحين المخبز وحده)</p>
        @endif
        @if ($report['materials'] === [])
            <p>لا حركة في المخزن في هذه الفترة.</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>المادة</th>
                        <th>أول الفترة</th>
                        @foreach (StockReportService::KINDS as $kind)<th>{{ $kind['label'] }}</th>@endforeach
                        <th>آخر الفترة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['materials'] as $row)
                        <tr>
                            <td>{{ $row['material']->name }}</td>
                            <td>{{ $qty($row['opening'], $row['material']) }}</td>
                            @foreach (array_keys(StockReportService::KINDS) as $key)
                                <td>{{ bccomp($row['kinds'][$key], '0', 3) === 0 ? '—' : ($key === 'counted' ? $signed($row['kinds'][$key], $row['material']) : $qty($row['kinds'][$key], $row['material'])) }}</td>
                            @endforeach
                            <td><strong>{{ $qty($row['closing'], $row['material']) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    @if ($report['counts'] !== [])
        <section>
            <h2>الجرد</h2>
            @foreach ($report['counts'] as $line)
                @php($count = $line['count'])
                <p>
                    <strong>جرد {{ $count->decided_at->translatedFormat('j F') }}</strong> ({{ $count->status->label() }}{{ $count->decidedBy ? '، '.$count->decidedBy->name : '' }}):
                    @forelse ($line['differences'] as $difference)
                        {{ $difference['material']->name }} {{ $signed($difference['difference'], $difference['material']) }}@if ($difference['value'] !== null) ({{ $amount(ltrim($difference['value'], '-')) }})@endif{{ $loop->last ? '' : '، ' }}
                    @empty
                        طابق المسجَّل.
                    @endforelse
                </p>
            @endforeach
        </section>
    @endif

    <footer class="muted">
        الحركة بيوم العمل الذي سُجّلت فيه، وتسوية الجرد يوم اعتماده. الإلغاء يُطرح مما ألغاه. الإنتاج والتالف كميات خارجة.
    </footer>
</x-print-sheet>
