@php
    use App\Enums\AdjustmentKind;
    use App\Support\Arabic;
    use App\Support\Money;

    // Printed documents say "شيكل".
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $totals = $report['totals'];
    $frequency = fn ($payroll): string => match ($payroll->frequency) {
        App\Enums\PayFrequency::Daily => 'يومي',
        App\Enums\PayFrequency::Weekly => 'أسبوعي',
        App\Enums\PayFrequency::Monthly => 'شهري',
    };
    $range = fn ($payroll): string => $payroll->period_from->equalTo($payroll->period_to)
        ? $payroll->period_to->translatedFormat('j F')
        : $payroll->period_from->translatedFormat('j F').' – '.$payroll->period_to->translatedFormat('j F');
    $paidPeople = collect($report['workers'])->filter(fn ($row) => bccomp($row['net'], '0', 2) !== 0 || bccomp($row['advanced'], '0', 2) > 0 || bccomp($row['owes'], '0', 2) !== 0);
@endphp

<x-print-sheet :title="'تقرير العمال، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير العمال</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
    </x-slot>

    <dl class="figures">
        <div><dt>رواتب صُرفت في الفترة</dt><dd>{{ $amount($totals['paid']) }}</dd></div>
        <div><dt>صافي مسيرات الفترة</dt><dd>{{ $amount($totals['net']) }}</dd></div>
        <div><dt>سلف أُعطيت في الفترة</dt><dd>{{ $amount($totals['advanced']) }}</dd></div>
        <div><dt>على العمال من سلف الآن</dt><dd>{{ $amount($totals['owed']) }}</dd></div>
    </dl>

    @if ($totals['unpaid_count'] > 0)
        <p><strong>{{ Arabic::count($totals['unpaid_count'], 'مسير معتمد لم يُصرف بعد، صافيه', 'مسيران معتمدان لم يُصرفا بعد، صافيهما', 'مسيرات معتمدة لم تُصرف بعد، صافيها', 'مسيراً معتمداً لم يُصرف بعد، صافيها') }}</strong> {{ $amount($totals['unpaid']) }} (من أي فترة).</p>
    @endif

    @if ($report['workers'] !== [])
        <section>
            <h2>الحضور</h2>
            <table>
                <thead>
                    <tr><th>العامل</th><th>حاضر</th><th>نصف يوم</th><th>إجازة</th><th>غائب</th><th>لم يُسجَّل</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['workers'] as $row)
                        <tr>
                            <td>{{ $row['worker']->name }} <span class="muted">({{ $row['worker']->job }}{{ $row['worker']->is_active ? '' : '، موقوف' }})</span></td>
                            <td>{{ $row['present'] }}</td>
                            <td>{{ $row['half'] }}</td>
                            <td>{{ $row['leave'] }}</td>
                            <td>{{ $row['absent'] }}</td>
                            <td>{{ $row['unrecorded'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($paidPeople->isNotEmpty())
        <section>
            <h2>الرواتب والسلف</h2>
            <table>
                <thead>
                    <tr><th>العامل</th><th>الأجر</th><th>مكافآت</th><th>خصومات</th><th>سلف مستردة</th><th>الصافي</th><th>سلف أُعطيت</th><th>عليه الآن</th></tr>
                </thead>
                <tbody>
                    @foreach ($paidPeople as $row)
                        <tr>
                            <td>{{ $row['worker']->name }}</td>
                            <td>{{ $amount($row['wage']) }}</td>
                            <td>{{ $amount($row['bonuses']) }}</td>
                            <td>{{ $amount($row['deductions']) }}</td>
                            <td>{{ $amount($row['advances_back']) }}</td>
                            <td><strong>{{ $amount($row['net']) }}</strong></td>
                            <td>{{ $amount($row['advanced']) }}</td>
                            <td>{{ $amount($row['owes']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($report['payrolls'] !== [])
        <section>
            <h2>مسيرات الفترة</h2>
            @foreach ($report['payrolls'] as $payroll)
                <p>مسير {{ $frequency($payroll) }}، {{ $range($payroll) }}: {{ $amount($payroll->total_net) }} ({{ $payroll->status->label() }})</p>
            @endforeach
        </section>
    @endif

    @if ($report['adjustments'] !== [])
        <section>
            <h2>المكافآت والخصومات</h2>
            @foreach ($report['adjustments'] as $adjustment)
                <p>{{ $adjustment->applies_on->translatedFormat('j F') }}، {{ $adjustment->worker->name }}: {{ $adjustment->kind === AdjustmentKind::Bonus ? 'مكافأة' : 'خصم' }} {{ $amount($adjustment->amount) }}، {{ $adjustment->reason }}</p>
            @endforeach
        </section>
    @endif

    <footer class="muted">
        الحضور من ورقة الحضور اليومية؛ "لم يُسجَّل" ليست غياباً. المسير للفترة التي تنتهي فيها فترته، والمصروف بتاريخ صرفه.
    </footer>
</x-print-sheet>
