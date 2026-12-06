@php
    use App\Support\Money;
    use App\Support\Numbers;

    $kg = fn (string $value): string => Numbers::trimDecimal($value).' كغ';
    $moved = $report['moved'];
    $hasAny = fn (string $value): bool => bccomp($value, '0', 3) !== 0;

    // What was there, in, out, and what is left: a line that is zero says nothing.
    $flour = array_filter(['كان قبل الفترة' => $report['before']['flour'], 'استلمناه' => $moved['received'], 'خُبز منه' => $moved['used']], $hasAny);
    $bread = array_filter([
        'كان قبل الفترة' => $report['before']['bread'],
        'أُنتج' => $moved['baked'],
        'وُزّع مجاناً' => $moved['given'],
        'بيع بالسعر المدعوم' => $moved['sold'],
        'تلف أو بات' => $moved['spoiled'],
    ], $hasAny);
@endphp

<x-print-sheet :title="'تقرير '.$initiative->name" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير مبادرة: {{ $initiative->name }}</h1>
        <p>إلى: {{ $initiative->sponsor->name }}</p>
        <p>
            @if ($period['from'])
                من {{ $period['from']->translatedFormat('j F Y') }} إلى {{ $period['to']->translatedFormat('j F Y') }}
            @else
                من بداية المبادرة إلى {{ $period['to']->translatedFormat('j F Y') }}
            @endif
        </p>
    </x-slot>

    <section>
        <h2>ما استلمناه منكم</h2>
        @forelse ($report['receipts'] as $receipt)
            <p>{{ $receipt->material ? $receipt->label() : Money::format((string) $receipt->amount).' شيكل' }}</p>
        @empty
            <p>لا شيء في هذه الفترة.</p>
        @endforelse
    </section>

    @foreach (['الطحين' => [$flour, $report['left']['flour']], 'الخبز' => [$bread, $report['left']['bread']]] as $title => [$lines, $left])
        <section>
            <h2>{{ $title }}</h2>
            <table>
                <tbody>
                    @foreach ($lines as $label => $value)
                        <tr>
                            <td style="width: 50%">{{ $label }}</td>
                            <td>{{ $kg($value) }}</td>
                        </tr>
                    @endforeach
                    <tr class="closing">
                        <td>المتبقي</td>
                        <td>{{ $kg($left) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    @endforeach

    @php
        $money = $report['money'];
        $hasMoney = fn (string $value): bool => bccomp($value, '0', 2) !== 0;
    @endphp

    @if ($hasMoney($money['before']) || $hasMoney($money['received']) || $hasMoney($money['spent']))
        <section>
            <h2>المال</h2>
            <table>
                <tbody>
                    @if ($hasMoney($money['before']))
                        <tr>
                            <td style="width: 50%">كان قبل الفترة</td>
                            <td>{{ Money::format($money['before']) }} شيكل</td>
                        </tr>
                    @endif
                    @if ($hasMoney($money['received']))
                        <tr>
                            <td style="width: 50%">استلمناه</td>
                            <td>{{ Money::format($money['received']) }} شيكل</td>
                        </tr>
                    @endif
                    @foreach ($report['spending'] as $spending)
                        <tr>
                            <td style="width: 50%">صُرف على {{ $spending->category }}</td>
                            <td>{{ Money::format((string) $spending->amount) }} شيكل</td>
                        </tr>
                    @endforeach
                    <tr class="closing">
                        <td>المتبقي</td>
                        <td>{{ Money::format($money['left']) }} شيكل</td>
                    </tr>
                </tbody>
            </table>
        </section>
    @endif

    @if ($hasAny($moved['sold']))
        <section>
            <h2>البيع المدعوم</h2>
            <p>بيع {{ $kg($moved['sold']) }} بمبلغ {{ Money::format($report['revenue']) }} شيكل.</p>
        </section>
    @endif

    @if ($report['deliveries']->isNotEmpty())
        <section>
            <h2>لمن وُزّع الخبز مجاناً</h2>
            <table>
                <thead>
                    <tr>
                        <th>الجهة</th>
                        <th>المكان</th>
                        <th>الوزن</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['deliveries'] as $delivery)
                        <tr>
                            <td>{{ $delivery->organization }}</td>
                            <td>{{ $delivery->location }}</td>
                            <td>{{ $kg($delivery->bread_kg) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif
</x-print-sheet>
