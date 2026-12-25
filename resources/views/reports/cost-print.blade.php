@php
    use App\Support\Money;
    use App\Support\Numbers;

    // Printed documents say "شيكل".
    $amount = fn (?string $value): string => $value === null ? '—' : Money::format($value).' شيكل';
    $kg = fn (string $quantity): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' كغ';
    $percent = fn (?string $value): string => $value === null ? '' : ' ('.Numbers::ltr(ltrim($value, '-').'%').')';
    $margin = fn (?string $value): string => $value === null ? '—' : (bccomp($value, '0', 4) < 0 ? 'خسارة ' : 'ربح ').Money::format(ltrim($value, '-')).' شيكل';
    $bread = $report['bread'];
    $flour = $report['flour'];
    $shared = $report['shared'];
    $account = $report['account'];
    $price = $report['price'];
    $profitNegative = bccomp($account['profit'], '0', 2) < 0;
@endphp

<x-print-sheet :title="'تكلفة الكيلو والربح، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تكلفة الكيلو والربح</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
    </x-slot>

    @unless ($report['whole_months'])
        <p><strong>تنبيه:</strong> المصاريف والرواتب بتاريخ صرفها، فالفترة التي ليست أشهراً كاملة قد تُظهر تكلفة أقل أو أكثر من حقيقتها. الأشهر الكاملة أدق.</p>
    @endunless
    @if ($report['unknown_costs'] !== [])
        <p><strong>بلا سعر شراء معروف:</strong> {{ implode('، ', $report['unknown_costs']) }} (حُسبت بلا تكلفة).</p>
    @endif

    <dl class="figures">
        <div><dt>تكلفة الكيلو</dt><dd>{{ $amount($report['per_kilo']) }}</dd></div>
        <div><dt>متوسط سعر البيع</dt><dd>{{ $amount($price['price']) }}</dd></div>
        <div><dt>هامش الكيلو</dt><dd>{{ $margin($price['margin']) }}{{ $percent($price['margin_percent']) }}</dd></div>
        <div><dt>{{ $profitNegative ? 'خسارة تقديرية' : 'ربح تقديري' }}</dt><dd>{{ $amount(ltrim($account['profit'], '-')) }}</dd></div>
    </dl>

    <section>
        <h2>كيف حُسبت تكلفة الكيلو</h2>
        <p>
            الخبز الجيد {{ $kg($bread['all']) }}: منه للمبادرات {{ $kg($bread['initiatives']) }}، وأخذ الزبائن من طحينهم {{ $kg($bread['customers']) }}، فخبز المخبز {{ $kg($bread['bakery']) }}.
        </p>
        <table>
            <thead>
                <tr><th>الجزء</th><th>التفصيل</th><th>المبلغ</th><th>للكيلو</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td>الطحين، على خبز المخبز</td>
                    <td>{{ $kg($flour['bakery_kg']) }} × {{ $amount($flour['cost_per_kg']) }}</td>
                    <td>{{ $amount($flour['cost']) }}</td>
                    <td>{{ $amount($flour['per_kilo']) }}</td>
                </tr>
                <tr>
                    <td>المواد الأخرى والمصاريف، على كل الخبز</td>
                    <td>
                        @foreach ($shared['materials'] as $material){{ $material['name'] }} {{ $amount($material['value']) }}، @endforeach
                        @foreach ($shared['expenses'] as $expense){{ $expense['name'] }} {{ $amount($expense['amount']) }}{{ $loop->last ? '' : '، ' }}@endforeach
                    </td>
                    <td>{{ $amount($shared['total']) }}</td>
                    <td>{{ $amount($shared['per_kilo']) }}</td>
                </tr>
            </tbody>
        </table>
    </section>

    <section>
        <h2>سعر البيع مقابل التكلفة</h2>
        <table>
            <thead>
                <tr><th>البيع</th><th>الكيلوات</th><th>الإيراد</th><th>سعر الكيلو</th><th>الهامش</th></tr>
            </thead>
            <tbody>
                @foreach ($report['prices'] as $row)
                    <tr>
                        <td>{{ $row['label'] }}</td>
                        <td>{{ $kg($row['kg']) }}</td>
                        <td>{{ $amount($row['total']) }}</td>
                        <td>{{ $amount($row['price']) }}</td>
                        <td>{{ $margin($row['margin']) }}{{ $percent($row['margin_percent']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>

    <section>
        <h2>حساب الفترة</h2>
        <table>
            <tbody>
                <tr><td>مبيعات الخبز</td><td>{{ $amount($account['bread_sales']) }}</td></tr>
                <tr><td>أجرة خدمة الطحين</td><td>{{ $amount($account['flour_service']) }}</td></tr>
                <tr><td><strong>الإيراد</strong></td><td><strong>{{ $amount($account['revenue']) }}</strong></td></tr>
                <tr><td>يُطرح: طحين المخبز المخبوز</td><td>{{ $amount($account['flour']) }}</td></tr>
                <tr><td>يُطرح: المواد الأخرى</td><td>{{ $amount($account['materials']) }}</td></tr>
                <tr><td>يُطرح: المصاريف</td><td>{{ $amount($account['expenses']) }}</td></tr>
                <tr><td>يُطرح: تالف المخزن</td><td>{{ $amount($account['damaged']) }}</td></tr>
                <tr><td>يُطرح: نقص الجرد</td><td>{{ $amount($account['count_short']) }}</td></tr>
                <tr><td><strong>{{ $profitNegative ? 'خسارة تقديرية' : 'ربح تقديري' }}</strong></td><td><strong>{{ $amount(ltrim($account['profit'], '-')) }}</strong></td></tr>
            </tbody>
        </table>
    </section>

    <footer class="muted">
        التكلفة مما خُبز، بالمتوسط المرجّح لسعر كل مادة. طحين الزبائن والمبادرات بلا ثمن على المخبز. المصاريف بتاريخ صرفها، ومصاريف المبادرات لا تدخل. الربح تقديري: بلا إهلاك، والإيراد بتاريخ الفاتورة.
    </footer>
</x-print-sheet>
