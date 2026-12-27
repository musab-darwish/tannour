@php
    use App\Support\Arabic;
    use App\Support\Money;

    // Printed documents say "شيكل".
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $totals = $report['totals'];
    $closed = collect($report['shifts'])->filter(fn ($line) => $line['shift']->closed_at !== null);
    $open = collect($report['shifts'])->filter(fn ($line) => $line['shift']->closed_at === null);
@endphp

<x-print-sheet :title="'تقرير الورديات، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير الورديات</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
    </x-slot>

    <dl class="figures">
        <div><dt>الورديات المغلقة</dt><dd>{{ $totals['closed'] }}@if ($totals['open'] > 0) (ومعها {{ Arabic::count($totals['open'], 'وردية مفتوحة', 'ورديتان مفتوحتان', 'ورديات مفتوحة', 'وردية مفتوحة') }})@endif</dd></div>
        <div><dt>العجز</dt><dd>{{ $amount($totals['short']) }}</dd></div>
        <div><dt>الزيادة</dt><dd>{{ $amount($totals['over']) }}</dd></div>
        <div><dt>النقد المُسلَّم</dt><dd>{{ $amount($totals['handed_over']) }}</dd></div>
    </dl>

    @if ($report['cashiers'] !== [])
        <section>
            <h2>حسب الكاشير</h2>
            <table>
                <thead>
                    <tr><th>الكاشير</th><th>الورديات</th><th>الفواتير</th><th>نقد مستلم</th><th>تحويلات</th><th>العجز</th><th>الزيادة</th><th>الخصومات</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['cashiers'] as $cashier)
                        <tr>
                            <td>{{ $cashier['user']->name }}@if ($cashier['worst']) <span class="muted">(أكبر عجز {{ $amount($cashier['worst']) }})</span>@endif</td>
                            <td>{{ $cashier['shifts'] }}</td>
                            <td>{{ $cashier['sales'] }}</td>
                            <td>{{ $amount($cashier['cash_in']) }}</td>
                            <td>{{ $amount($cashier['transfers']) }}</td>
                            <td>{{ $amount($cashier['short']) }}</td>
                            <td>{{ $amount($cashier['over']) }}</td>
                            <td>{{ $cashier['discounts'] > 0 ? $amount($cashier['discounts_total']).' في '.Arabic::count($cashier['discounts'], 'فاتورة واحدة', 'فاتورتين', 'فواتير', 'فاتورة') : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($closed->isNotEmpty())
        <section>
            <h2>الورديات</h2>
            <table>
                <thead>
                    <tr><th>الوردية</th><th>المتوقع</th><th>المعدود</th><th>الفرق</th><th>المُسلَّم</th></tr>
                </thead>
                <tbody>
                    @foreach ($closed as $line)
                        @php($shift = $line['shift'])
                        <tr>
                            <td>
                                {{ $shift->user->name }}، {{ $shift->opened_at->translatedFormat('j F') }} <span class="ltr">{{ $shift->opened_at->format('H:i') }}–{{ $shift->closed_at->format('H:i') }}</span>
                                @if ($shift->wasOpenedLate())
                                    <br><span class="muted">كُتب وقت الفتح باليد، وسُجّلت الساعة {{ $shift->created_at->format('H:i') }}</span>
                                @endif
                                @if ($shift->wasClosedLate())
                                    <br><span class="muted">كُتب وقت الإغلاق باليد، وسُجّل {{ $shift->updated_at->translatedFormat('j F، H:i') }}{{ $line['closed_by_other'] ? '' : ': '.$shift->close_note }}</span>
                                @endif
                                @if ($line['closed_by_other'])
                                    <br><span class="muted">أغلقها {{ $shift->closedBy?->name }}: {{ $shift->close_note }}</span>
                                @endif
                                @if ($line['handover'] !== null && bccomp($line['handover'], '0', 2) !== 0)
                                    <br><span class="muted">فُتحت بـ{{ $amount($shift->opening_cash) }}، والمتروك قبلها {{ $amount(bcsub($shift->opening_cash, $line['handover'], 2)) }}</span>
                                @endif
                            </td>
                            <td>{{ $amount($shift->expected_cash) }}</td>
                            <td>{{ $amount($shift->counted_cash) }}</td>
                            <td>{{ bccomp($shift->difference, '0', 2) === 0 ? 'مطابق' : (bccomp($shift->difference, '0', 2) < 0 ? 'عجز ' : 'زيادة ').$amount(ltrim($shift->difference, '-')) }}</td>
                            <td>{{ $amount($line['handed_over']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($open->isNotEmpty())
        <section>
            <h2>مفتوحة لم تُعدّ</h2>
            @foreach ($open as $line)
                <p>{{ $line['shift']->user->name }}، فُتحت {{ $line['shift']->opened_at->translatedFormat('j F، H:i') }}@if ($line['forgotten']) (منسية من يوم سابق)@endif @if ($line['shift']->wasOpenedLate()) (كُتب وقت الفتح باليد، وسُجّلت الساعة {{ $line['shift']->created_at->format('H:i') }})@endif</p>
            @endforeach
        </section>
    @endif

    <footer class="muted">
        الوردية تُحسب ليوم العمل الذي فُتحت فيه، بأرقامها كما حُفظت عند عدّها. المُسلَّم = المعدود ناقص المتروك في الدرج.
    </footer>
</x-print-sheet>
