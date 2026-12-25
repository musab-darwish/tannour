@php
    use App\Support\Money;
    use App\Support\Numbers;

    $kg = fn (string $quantity): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' كغ';
    $percent = fn (?string $value): string => $value === null ? '—' : Numbers::ltr($value.'%');
    $bread = $report['bread'];
    $flour = $report['flour'];
    $shared = $report['shared'];
    $account = $report['account'];
    $price = $report['price'];
    $losing = $price['margin'] !== null && bccomp($price['margin'], '0', 4) < 0;
    $profitNegative = bccomp($account['profit'], '0', 2) < 0;
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.cost" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        التكلفة مما خُبز لا مما اشتُري، بالمتوسط المرجّح لسعر كل مادة. طحين الزبائن والمبادرات بلا ثمن على المخبز، فتكلفة الطحين على خبز المخبز وحده، وباقي المواد والمصاريف على كل الخبز.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.cost.print', ['from' => $from, 'to' => $to])" />

    @unless ($report['whole_months'])
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
            المصاريف والرواتب بتاريخ صرفها، فالفترة التي ليست أشهراً كاملة قد تُظهر تكلفة أقل أو أكثر من حقيقتها. الأشهر الكاملة أدق.
        </p>
    @endunless

    @if ($report['unknown_costs'] !== [])
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
            لا سعر شراء معروفاً لـ: {{ implode('، ', $report['unknown_costs']) }}. حُسبت بلا تكلفة، فالرقم أقل من الحقيقة حتى تُسجَّل مشترياتها.
        </p>
    @endif

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">تكلفة الكيلو</p>
            @if ($report['per_kilo'] !== null)
                <p class="text-xl font-bold"><x-money :amount="$report['per_kilo']" /></p>
            @else
                <p class="text-xl font-bold">—</p>
            @endif
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">متوسط سعر البيع</p>
            @if ($price['price'] !== null)
                <p class="text-xl font-bold"><x-money :amount="$price['price']" /></p>
            @else
                <p class="text-xl font-bold">—</p>
            @endif
        </div>
        <div @class(['rounded-lg border px-4 py-3', 'border-line bg-surface' => ! $losing, 'border-danger/40 bg-danger-soft' => $losing])>
            <p class="text-sm text-ink-muted">{{ $losing ? 'خسارة الكيلو' : 'هامش الكيلو' }}</p>
            @if ($price['margin'] !== null)
                <p @class(['text-xl font-bold', 'text-danger-ink' => $losing])>
                    <x-money :amount="ltrim($price['margin'], '-')" />
                    <span class="text-sm font-medium">({{ $percent(ltrim((string) $price['margin_percent'], '-')) }})</span>
                </p>
            @else
                <p class="text-xl font-bold">—</p>
            @endif
        </div>
        <div @class(['rounded-lg border px-4 py-3', 'border-line bg-surface' => ! $profitNegative, 'border-danger/40 bg-danger-soft' => $profitNegative])>
            <p class="text-sm text-ink-muted">{{ $profitNegative ? 'خسارة تقديرية' : 'ربح تقديري' }}</p>
            <x-money :amount="ltrim($account['profit'], '-')" :class="'text-xl font-bold'.($profitNegative ? ' text-danger-ink' : '')" />
        </div>
    </div>

    <section class="flex flex-col gap-3" aria-labelledby="bread">
        <h2 id="bread" class="text-lg font-bold">الخبز</h2>
        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="rounded-lg border border-line bg-surface px-4 py-3"><dt class="text-sm text-ink-muted">كل الخبز الجيد</dt><dd class="font-bold">{{ $kg($bread['all']) }}</dd></div>
            <div class="rounded-lg border border-line bg-surface px-4 py-3"><dt class="text-sm text-ink-muted">منه للمبادرات</dt><dd class="font-bold">{{ $kg($bread['initiatives']) }}</dd></div>
            <div class="rounded-lg border border-line bg-surface px-4 py-3"><dt class="text-sm text-ink-muted">ومنه أخذه الزبائن من طحينهم</dt><dd class="font-bold">{{ $kg($bread['customers']) }}</dd></div>
            <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3"><dt class="text-sm text-ink-muted">خبز المخبز</dt><dd class="font-bold">{{ $kg($bread['bakery']) }}</dd></div>
        </dl>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="how">
        <h2 id="how" class="text-lg font-bold">كيف حُسبت تكلفة الكيلو</h2>
        <div class="grid gap-3 lg:grid-cols-2">
            <div class="flex flex-col gap-2 rounded-lg border border-line bg-surface p-4">
                <h3 class="font-bold">١. الطحين، على خبز المخبز</h3>
                <dl class="flex flex-col gap-1">
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">طحين المخبز المخبوز</dt><dd class="shrink-0">{{ $kg($flour['bakery_kg']) }}</dd></div>
                    <div class="flex justify-between gap-2">
                        <dt class="text-ink-muted">متوسط سعر الكيلو</dt>
                        <dd class="shrink-0">@if ($flour['cost_per_kg'] !== null)<x-money :amount="$flour['cost_per_kg']" />@else — @endif</dd>
                    </div>
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">تكلفته</dt><dd class="shrink-0"><x-money :amount="$flour['cost']" /></dd></div>
                    <div class="flex justify-between gap-2 border-t border-line pt-1 font-bold">
                        <dt>÷ {{ $kg($bread['bakery']) }} خبز المخبز</dt>
                        <dd class="shrink-0">@if ($flour['per_kilo'] !== null)<x-money :amount="$flour['per_kilo']" /> للكيلو@else — @endif</dd>
                    </div>
                </dl>
                <p class="text-sm text-ink-muted">طحين الدفعات عدا دفعات المبادرات، ناقص الطحين الذي يقابل خبز الزبائن المسحوب في الفترة. هدر الفرن فيه: طحين خُبز ولم يعطِ خبزاً جيداً.</p>
            </div>

            <div class="flex flex-col gap-2 rounded-lg border border-line bg-surface p-4">
                <h3 class="font-bold">٢. المواد الأخرى والمصاريف، على كل الخبز</h3>
                <dl class="flex flex-col gap-1">
                    @foreach ($shared['materials'] as $material)
                        <div class="flex justify-between gap-2">
                            <dt class="text-ink-muted">{{ $material['name'] }} <span class="text-sm">({{ Numbers::ltr(Numbers::trimDecimal($material['quantity'])) }} {{ $material['unit'] }})</span></dt>
                            <dd class="shrink-0"><x-money :amount="$material['value']" /></dd>
                        </div>
                    @endforeach
                    @foreach ($shared['expenses'] as $expense)
                        <div class="flex justify-between gap-2">
                            <dt class="text-ink-muted">مصروف: {{ $expense['name'] }}</dt>
                            <dd class="shrink-0"><x-money :amount="$expense['amount']" /></dd>
                        </div>
                    @endforeach
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">المجموع</dt><dd class="shrink-0"><x-money :amount="$shared['total']" /></dd></div>
                    <div class="flex justify-between gap-2 border-t border-line pt-1 font-bold">
                        <dt>÷ {{ $kg($bread['all']) }} كل الخبز</dt>
                        <dd class="shrink-0">@if ($shared['per_kilo'] !== null)<x-money :amount="$shared['per_kilo']" /> للكيلو@else — @endif</dd>
                    </div>
                </dl>
                <p class="text-sm text-ink-muted">المصاريف بتاريخ صرفها، والرواتب منها. مصاريف المبادرات من مالها فلا تدخل.</p>
            </div>
        </div>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="prices">
        <h2 id="prices" class="text-lg font-bold">سعر البيع مقابل التكلفة</h2>
        <x-table>
            <thead>
                <tr>
                    <th scope="col">البيع</th>
                    <th scope="col">الكيلوات</th>
                    <th scope="col">الإيراد</th>
                    <th scope="col">سعر الكيلو</th>
                    <th scope="col">الهامش</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['prices'] as $row)
                    @php($negative = $row['margin'] !== null && bccomp($row['margin'], '0', 4) < 0)
                    <tr wire:key="price-{{ $row['key'] }}">
                        <td class="cell-title">{{ $row['label'] }}</td>
                        <td data-label="الكيلوات">{{ $kg($row['kg']) }}</td>
                        <td data-label="الإيراد"><x-money :amount="$row['total']" /></td>
                        <td data-label="سعر الكيلو">@if ($row['price'] !== null)<x-money :amount="$row['price']" />@else — @endif</td>
                        <td data-label="الهامش" @class(['font-bold', 'text-danger-ink' => $negative])>
                            @if ($row['margin'] !== null)
                                {{ $negative ? 'خسارة' : 'ربح' }} <x-money :amount="ltrim($row['margin'], '-')" /> ({{ $percent(ltrim((string) $row['margin_percent'], '-')) }})
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <p class="text-sm text-ink-muted">البيع المدعوم من خبز طحين المبادرات، فطحينه بلا ثمن على المخبز: يُقارن بالمواد الأخرى والمصاريف وحدها.</p>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="account">
        <h2 id="account" class="text-lg font-bold">حساب الفترة</h2>
        <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
            <div class="flex justify-between gap-2 px-4 py-2"><dt>مبيعات الخبز</dt><dd class="shrink-0"><x-money :amount="$account['bread_sales']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt>أجرة خدمة الطحين</dt><dd class="shrink-0"><x-money :amount="$account['flour_service']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2 font-bold"><dt>الإيراد</dt><dd class="shrink-0"><x-money :amount="$account['revenue']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt class="text-ink-muted">ناقص: طحين المخبز المخبوز</dt><dd class="shrink-0"><x-money :amount="$account['flour']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt class="text-ink-muted">ناقص: المواد الأخرى</dt><dd class="shrink-0"><x-money :amount="$account['materials']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt class="text-ink-muted">ناقص: المصاريف</dt><dd class="shrink-0"><x-money :amount="$account['expenses']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt class="text-ink-muted">ناقص: خسائر (تالف المخزن)</dt><dd class="shrink-0"><x-money :amount="$account['damaged']" /></dd></div>
            <div class="flex justify-between gap-2 px-4 py-2"><dt class="text-ink-muted">ناقص: خسائر (نقص الجرد)</dt><dd class="shrink-0"><x-money :amount="$account['count_short']" /></dd></div>
            <div @class(['flex justify-between gap-2 px-4 py-2 font-bold', 'text-danger-ink' => $profitNegative])>
                <dt>{{ $profitNegative ? 'خسارة تقديرية' : 'ربح تقديري' }}</dt>
                <dd class="shrink-0"><x-money :amount="ltrim($account['profit'], '-')" /></dd>
            </div>
        </dl>
        <p class="text-sm text-ink-muted">تقديري: بمتوسطات أسعار الشراء، وبلا إهلاك للأفران والمعدات، ولا ما لم يُسجَّل. الإيراد بتاريخ الفاتورة لا بتاريخ وصول المال.</p>
    </section>
</div>
