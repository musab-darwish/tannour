@php
    use App\Support\Arabic;
    use App\Support\Money;
    use App\Support\Numbers;

    // Printed documents say "شيكل".
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $kg = fn (string $value): string => Numbers::trimDecimal($value).' كغ';
    $received = $report['received'];
@endphp

<x-print-sheet :title="'تقرير المبيعات، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير المبيعات</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
        @if ($period->isOpen())
            <p class="muted">اليوم ضمن الفترة: الأرقام حتى وقت الطباعة.</p>
        @endif
    </x-slot>

    <dl class="figures">
        <div><dt>المبيعات</dt><dd>{{ $amount($report['sold']['total']) }}</dd></div>
        <div><dt>الفواتير</dt><dd>{{ $report['sold']['count'] }}</dd></div>
        <div><dt>الخبز المباع</dt><dd>{{ $kg($report['sold']['kg']) }}</dd></div>
        <div><dt>صافي المقبوض</dt><dd>{{ $amount($received['net']) }}</dd></div>
    </dl>

    <section>
        <h2>حسب نوع البيع</h2>
        <table>
            <thead>
                <tr><th>النوع</th><th>الفواتير</th><th>الخبز</th><th>المبلغ</th></tr>
            </thead>
            <tbody>
                @foreach ($report['kinds'] as $kind)
                    <tr @class(['muted' => $kind['count'] === 0])>
                        <td>{{ $kind['label'] }}</td>
                        <td>{{ $kind['count'] }}</td>
                        <td>{{ $kg($kind['kg']) }}</td>
                        <td>{{ $amount($kind['total']) }}</td>
                    </tr>
                @endforeach
                <tr class="closing">
                    <td>المجموع</td>
                    <td>{{ $report['sold']['count'] }}</td>
                    <td>{{ $kg($report['sold']['kg']) }}</td>
                    <td>{{ $amount($report['sold']['total']) }}</td>
                </tr>
            </tbody>
        </table>
    </section>

    <section>
        <h2>المقبوض حسب طريقة الدفع</h2>
        <table>
            <tbody>
                <tr><td>نقداً</td><td>{{ $amount($received['cash']) }}</td></tr>
                @foreach ($received['transfers'] as $transfer)
                    <tr><td>تحويل مؤكد: {{ $transfer['name'] }}</td><td>{{ $amount($transfer['amount']) }}</td></tr>
                @endforeach
                @if (bccomp($received['refunds_cash'], '0', 2) > 0)
                    <tr><td>يُطرح: مردود نقداً</td><td>{{ $amount($received['refunds_cash']) }}</td></tr>
                @endif
                @if (bccomp($received['refunds_transfer'], '0', 2) > 0)
                    <tr><td>يُطرح: مردود بتحويل</td><td>{{ $amount($received['refunds_transfer']) }}</td></tr>
                @endif
                <tr class="closing"><td>صافي المقبوض</td><td>{{ $amount($received['net']) }}</td></tr>
            </tbody>
        </table>
        @if ($received['pending_count'] > 0)
            <p>و{{ Arabic::count($received['pending_count'], 'تحويل واحد', 'تحويلان', 'تحويلات', 'تحويلاً') }} بانتظار التأكيد بمبلغ {{ $amount($received['pending']) }}، لا تُحسب حتى تُؤكَّد.</p>
        @endif
    </section>

    @if ($report['discounts']['count'] > 0)
        <section>
            <h2>الخصومات</h2>
            <table>
                <thead>
                    <tr><th>أعطاها</th><th>الفواتير</th><th>مجموع الخصم</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['discounts']['by'] as $row)
                        <tr><td>{{ $row['name'] }}</td><td>{{ $row['count'] }}</td><td>{{ $amount($row['total']) }}</td></tr>
                    @endforeach
                    <tr class="closing"><td>المجموع</td><td>{{ $report['discounts']['count'] }}</td><td>{{ $amount($report['discounts']['total']) }}</td></tr>
                </tbody>
            </table>
        </section>
    @endif

    @if ($report['cancelled']->isNotEmpty())
        <section>
            <h2>الفواتير الملغاة</h2>
            <table>
                <thead>
                    <tr><th>الفاتورة</th><th>ألغيت</th><th>ألغاها</th><th>السبب</th><th>المبلغ</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['cancelled'] as $invoice)
                        <tr>
                            <td><span class="ltr">{{ $invoice->number }}</span> ({{ $invoice->initiative_id ? 'بيع مدعوم' : $invoice->type->label() }})</td>
                            <td class="ltr">{{ $invoice->cancelled_at->format('Y-m-d H:i') }}</td>
                            <td>{{ $invoice->cancelledBy?->name }}</td>
                            <td>{{ $invoice->cancelled_reason }}</td>
                            <td>{{ $amount($invoice->total) }}</td>
                        </tr>
                    @endforeach
                    <tr class="closing"><td colspan="4">المجموع ({{ $report['cancelled']->count() }})</td><td>{{ $amount($report['cancelled_total']) }}</td></tr>
                </tbody>
            </table>
        </section>
    @endif

    @if ($report['daily'] !== [])
        <section>
            <h2>يوماً بيوم</h2>
            <table>
                <thead>
                    <tr><th>اليوم</th><th>الفواتير</th><th>الخبز</th><th>المحل</th><th>المؤسسات</th><th>المجموع</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['daily'] as $day)
                        <tr @class(['muted' => $day['count'] === 0])>
                            <td>{{ $day['day']->translatedFormat('l j F') }}</td>
                            <td>{{ $day['count'] }}</td>
                            <td>{{ $kg($day['kg']) }}</td>
                            <td>{{ $amount($day['shop']) }}</td>
                            <td>{{ $amount($day['institutions']) }}</td>
                            <td>{{ $amount($day['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <footer class="muted">
        المبيعات بتاريخ إصدار الفاتورة، والمقبوض بتاريخ وصول المال. يوم العمل يبدأ الساعة <span class="ltr">{{ \App\Support\WorkDay::startHour() }}:00</span>.
    </footer>
</x-print-sheet>
