<div class="mx-auto flex max-w-5xl flex-col gap-6">
    <div>
        <h2 class="font-display text-2xl font-bold">أهلاً، {{ $user->name }}</h2>
        <p class="mt-1 text-ink-muted">{{ today()->translatedFormat('l j F Y') }}</p>
    </div>

    {{-- Backups: silent when recent, loud when missing or old. --}}
    @if ($backup && $backup['stale'])
        <div role="alert" class="rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">
                @if ($backup['latest'])
                    آخر نسخة احتياطية {{ $backup['latest']['at']->diffForHumans() }}.
                @else
                    لا توجد أي نسخة احتياطية للبيانات بعد.
                @endif
            </p>
            <p class="mt-1 text-sm">تأكد أن جدولة النسخ تعمل على الخادم، أو شغّل <span dir="ltr" class="font-mono">php artisan app:backup</span>. بلا نسخة احتياطية قد تضيع الفواتير والحسابات كلها مع عطل واحد.</p>
        </div>
    @endif

    {{-- The cashier's own day: their shift, and the way to the counter. --}}
    @if ($canSell || $managesShifts)
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5" aria-label="ورديتي">
            <div>
                @if ($myShift?->isLeftOver())
                    <x-badge tone="danger">ورديتك مفتوحة منذ {{ $myShift->opened_at->translatedFormat('l j F') }}</x-badge>
                    <p class="mt-2 text-ink-muted">أغلقها بعدّ النقد قبل البيع النقدي.</p>
                @elseif ($myShift)
                    <x-badge tone="success">ورديتك مفتوحة</x-badge>
                    <p class="mt-2 text-ink-muted">منذ {{ $myShift->opened_at->format('H:i') }}، بدأت بـ {{ \App\Support\Money::display($myShift->opening_cash) }}.</p>
                @elseif ($managesShifts)
                    <x-badge tone="warning">لا وردية مفتوحة</x-badge>
                    <p class="mt-2 text-ink-muted">افتح وردية لتبيع نقداً.</p>
                @endif
            </div>

            <div class="flex gap-2 max-sm:*:flex-1">
                @if ($managesShifts)
                    <x-button-link :href="route('shift')" variant="secondary">الوردية</x-button-link>
                @endif
                @if ($canSell)
                    <x-button-link :href="route('sell')" size="lg">البيع</x-button-link>
                @endif
            </div>
        </section>
    @endif

    {{-- What needs attention, worst first; each line leads to where it is put right. --}}
    <section class="flex flex-col gap-3" aria-labelledby="alerts-title">
        <h2 id="alerts-title" class="flex items-center gap-2 text-lg font-bold">
            تنبيهات
            @if ($alerts !== [])
                <x-badge :tone="$alerts[0]['tone']">{{ count($alerts) }}</x-badge>
            @endif
        </h2>

        @if ($alerts === [])
            <p class="text-ink-muted">لا تنبيهات الآن.</p>
        @else
            <ul class="flex flex-col gap-2">
                @foreach ($alerts as $alert)
                    <li wire:key="alert-{{ $alert['key'] }}">
                        <a
                            href="{{ $alert['url'] }}"
                            wire:navigate
                            @class([
                                'flex items-center gap-3 rounded-lg border border-s-4 border-line bg-surface px-4 py-3 transition-colors hover:bg-wheat-soft',
                                'border-s-danger' => $alert['tone'] === 'danger',
                                'border-s-warning' => $alert['tone'] === 'warning',
                                'border-s-line' => $alert['tone'] === 'neutral',
                            ])
                        >
                            <span class="min-w-0 flex-1">
                                <span @class(['block font-bold', 'text-danger-ink' => $alert['tone'] === 'danger', 'text-warning-ink' => $alert['tone'] === 'warning'])>{{ $alert['title'] }}</span>
                                <span class="mt-0.5 block text-sm text-ink-muted">{{ $alert['detail'] }}</span>
                            </span>
                            <svg class="size-5 shrink-0 text-ink-muted rtl:-scale-x-100" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m8 5 5 5-5 5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- The day in figures, for whoever sees them. --}}
    @if ($seesFigures)
        <section class="flex flex-col gap-3" aria-labelledby="today-title">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="today-title" class="text-lg font-bold">
                    اليوم
                    {{-- Past midnight the figures are still the working day that began yesterday. --}}
                    @unless (\App\Support\WorkDay::today()->isSameDay(now()))
                        <span class="text-sm font-normal text-ink-muted">(يوم عمل {{ \App\Support\WorkDay::today()->translatedFormat('l j F') }}، حتى {{ sprintf('%02d:00', \App\Support\WorkDay::startHour()) }})</span>
                    @endunless
                </h2>
                <a href="{{ route('invoices.index', ['day' => \App\Support\WorkDay::today()->toDateString()]) }}" wire:navigate class="text-sm text-crust underline-offset-4 hover:underline">فواتير اليوم</a>
            </div>

            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                @php
                    $invoices = fn (int $count): string => $count === 0 ? 'لا فواتير' : \App\Support\Arabic::count($count, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة');
                @endphp
                {{-- The shop's day, with its discounts: a discount is only given at the counter. --}}
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">مبيعات المحل</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$today['shop_total']" /></dd>
                    <dd class="text-sm text-ink-muted">
                        {{ $invoices($today['shop_count']) }}@if (bccomp($today['discounts_total'], '0', 2) > 0)، خصومات <x-money :amount="$today['discounts_total']" /> على {{ \App\Support\Arabic::count($today['discounts_count'], 'فاتورة واحدة', 'فاتورتين', 'فواتير', 'فاتورة') }}@endif
                    </dd>
                </div>
                {{-- An institution's bread is delivered now and paid later: not in a drawer. --}}
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">تسليمات المؤسسات</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$today['institution_total']" /></dd>
                    <dd class="text-sm text-ink-muted">
                        @if ($today['institution_count'] === 0)
                            لا تسليمات
                        @elseif (bccomp($today['on_credit'], $today['institution_total'], 2) === 0)
                            {{ $invoices($today['institution_count']) }}، لم يُدفع منها شيء
                        @elseif (bccomp($today['on_credit'], '0', 2) > 0)
                            {{ $invoices($today['institution_count']) }}، منها <x-money :amount="$today['on_credit']" /> آجلة
                        @else
                            {{ $invoices($today['institution_count']) }}، مدفوعة
                        @endif
                    </dd>
                </div>
                @foreach ([['نقداً', $today['cash']], ['تحويلات', $today['transfers']]] as [$label, $amount])
                    <div class="rounded-lg border border-line bg-surface p-4">
                        <dt class="text-sm text-ink-muted">{{ $label }}</dt>
                        <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$amount" /></dd>
                        <dd class="text-sm text-ink-muted">بعد المردود</dd>
                    </div>
                @endforeach
            </dl>

            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">الخبز المخبوز</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl">{{ \App\Support\Numbers::ltr(\App\Support\Numbers::trimDecimal($today['bread'])) }} <span class="text-base font-medium">كغ</span></dd>
                    <dd class="text-sm text-ink-muted">
                        @if ($today['pending_batches'] > 0)
                            <span class="text-warning-ink">{{ \App\Support\Arabic::count($today['pending_batches'], 'دفعة تنتظر', 'دفعتان تنتظران', 'دفعات تنتظر', 'دفعة تنتظر') }} التأكيد</span>
                        @else
                            جيد، بعد الهدر
                        @endif
                    </dd>
                </div>
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">هدر الفرن</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl">{{ \App\Support\Numbers::ltr(\App\Support\Numbers::trimDecimal($today['waste'])) }} <span class="text-base font-medium">كغ</span></dd>
                    <dd class="text-sm text-ink-muted">{{ $today['waste_percent'] === null ? 'لا خَبز بعد' : \App\Support\Numbers::ltr($today['waste_percent'].'%').' من المتوقع' }}</dd>
                </div>
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">في الأدراج الآن</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$inDrawers" /></dd>
                    <dd class="text-sm text-ink-muted">{{ $openShifts->isEmpty() ? 'لا وردية مفتوحة' : \App\Support\Arabic::count($openShifts->count(), 'وردية مفتوحة واحدة', 'ورديتان مفتوحتان', 'ورديات مفتوحة', 'وردية مفتوحة') }}</dd>
                </div>
                @if ($debts)
                    <div @class(['rounded-lg border p-4', 'border-line bg-surface' => bccomp($debts['overdue'], '0', 2) === 0, 'border-danger/40 bg-danger-soft' => bccomp($debts['overdue'], '0', 2) > 0])>
                        <dt class="text-sm text-ink-muted">على المؤسسات</dt>
                        <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$debts['owed']" /></dd>
                        <dd class="text-sm">
                            @if (bccomp($debts['overdue'], '0', 2) > 0)
                                <a href="{{ route('reports.debts') }}" wire:navigate class="text-danger-ink underline underline-offset-4">منها <x-money :amount="$debts['overdue']" /> متأخر</a>
                            @else
                                <span class="text-ink-muted">لا متأخر</span>
                            @endif
                        </dd>
                    </div>
                @endif
            </dl>

            @if ($today['cancelled_count'] > 0)
                <p class="rounded-md bg-danger-soft px-3 py-2 text-sm text-danger-ink">
                    أُلغيت اليوم {{ \App\Support\Arabic::count($today['cancelled_count'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }}.
                    <a href="{{ route('invoices.index', ['status' => 'cancelled']) }}" wire:navigate class="font-medium underline underline-offset-4">عرضها</a>
                </p>
            @endif
        </section>

        {{-- The shop's sales over the last 30 working days; the institutions' deliveries beside them, in the table. --}}
        @php
            // The average over finished days that sold: a day the bakery was shut is no day of selling.
            $finished = array_filter($salesDays, fn (array $day): bool => ! $day['today'] && $day['count'] > 0);
            $salesTotal = array_reduce($salesDays, fn (string $sum, array $day): string => bcadd($sum, $day['total'], 2), '0.00');
            $deliveredTotal = array_reduce($salesDays, fn (string $sum, array $day): string => bcadd($sum, $day['institutions'], 2), '0.00');
            $finishedTotal = array_reduce($finished, fn (string $sum, array $day): string => bcadd($sum, $day['total'], 2), '0.00');
            $last = array_key_last($salesDays);
            $bars = array_map(fn (array $day, int $index): array => [
                'value' => $day['total'],
                'axis' => ($last - $index) % 7 === 0 ? $day['day']->format('j/n') : null,
                'muted' => $day['today'],
                'readout' => [
                    'value' => \App\Support\Money::display($day['total']),
                    'label' => ($day['today'] ? 'اليوم حتى الآن' : $day['day']->translatedFormat('l j F')).' · '.$invoices($day['count'])
                        .(bccomp($day['institutions'], '0', 2) > 0 ? ' · وسُلّم للمؤسسات '.\App\Support\Money::display($day['institutions']) : ''),
                ],
            ], $salesDays, array_keys($salesDays));
        @endphp
        <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="sales-chart-title">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2 id="sales-chart-title" class="text-lg font-bold">مبيعات المحل، آخر {{ \App\Support\Arabic::count(count($salesDays), 'يوم', 'يومين', 'أيام', 'يوماً') }}</h2>
                <p class="text-sm text-ink-muted">
                    المجموع <x-money :amount="$salesTotal" />،
                    ومعدل يوم البيع <x-money :amount="$finished === [] ? '0.00' : bcdiv($finishedTotal, (string) count($finished), 2)" />.
                    @if (bccomp($deliveredTotal, '0', 2) > 0)
                        وسُلّم للمؤسسات <x-money :amount="$deliveredTotal" />
                    @endif
                </p>
            </div>

            <x-chart.bars :bars="$bars" :label="'مبيعات المحل اليومية لآخر '.\App\Support\Arabic::count(count($salesDays), 'يوم', 'يومين', 'أيام', 'يوماً').'، مجموعها '.\App\Support\Money::display($salesTotal).'. الأرقام في الجدول تحت الرسم.'">
                <p class="text-xs text-ink-muted">عمود اليوم أفتح لأن اليوم لم ينتهِ. وتسليمات المؤسسات خارج الرسم: تأتي في فواتير كبيرة أيام تسليمها، فتُخفي يوم المحل.</p>
                <details class="group">
                    <summary class="cursor-pointer text-sm font-medium text-crust">الأرقام يوماً بيوم</summary>
                    <x-table class="mt-3">
                        <thead>
                            <tr>
                                <th scope="col">اليوم</th>
                                <th scope="col">فواتير المحل</th>
                                <th scope="col">مبيعات المحل</th>
                                <th scope="col">تسليمات المؤسسات</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (array_reverse($salesDays) as $day)
                                <tr wire:key="sales-day-{{ $day['day']->toDateString() }}">
                                    <td class="cell-title">{{ $day['day']->translatedFormat('l j F') }}{{ $day['today'] ? ' (حتى الآن)' : '' }}</td>
                                    <td data-label="فواتير المحل">{{ $day['count'] }}</td>
                                    <td data-label="مبيعات المحل"><x-money :amount="$day['total']" /></td>
                                    <td data-label="تسليمات المؤسسات">
                                        @if (bccomp($day['institutions'], '0', 2) > 0)
                                            <x-money :amount="$day['institutions']" />
                                        @else
                                            <span class="text-ink-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                </details>
            </x-chart.bars>
        </section>

        {{-- The cost of a kilo against what it sold for, month by month. --}}
        @if ($costMonths !== null)
            @php
                $priced = array_filter($costMonths, fn (array $month): bool => $month['cost'] !== null);
                $perKilo = fn (?string $value): string => $value === null ? '—' : \App\Support\Money::display(bcround($value, 2));
                $margin = function (array $month): string {
                    if ($month['cost'] === null || $month['price'] === null) {
                        return '';
                    }

                    $difference = bcsub(bcround($month['price'], 2), bcround($month['cost'], 2), 2);

                    return (bccomp($difference, '0', 2) < 0 ? 'خسارة ' : 'ربح ').\App\Support\Money::display(ltrim($difference, '-')).' للكيلو';
                };
                $points = array_map(fn (array $month): array => [
                    'axis' => \Illuminate\Support\Str::before($month['label'], ' '),
                    'readout' => [
                        'label' => $month['label'],
                        'values' => [$perKilo($month['cost']), $perKilo($month['price'])],
                        'note' => $margin($month),
                    ],
                ], $costMonths);
                $latestMonth = $costMonths[array_key_last($costMonths)];
            @endphp
            <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="cost-chart-title">
                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                    <h2 id="cost-chart-title" class="text-lg font-bold">تكلفة الكيلو وسعر بيعه، آخر {{ \App\Support\Arabic::count(count($costMonths), 'شهر', 'شهرين', 'أشهر', 'شهراً') }}</h2>
                    <a href="{{ route('reports.cost', ['from' => $latestMonth['from'], 'to' => $latestMonth['to']]) }}" wire:navigate class="text-sm text-crust underline-offset-4 hover:underline">تقرير التكلفة</a>
                </div>

                @if (count($priced) < 2)
                    <p class="rounded-lg border border-dashed border-line px-4 py-8 text-center text-ink-muted">يظهر بعد شهرين كاملين من التسجيل: التكلفة الشهرية تحتاج شهراً كاملاً من الخَبز والمصاريف.</p>
                @else
                    <x-chart.lines
                        :series="[
                            ['name' => 'تكلفة الكيلو', 'tone' => 'crust', 'values' => array_column($costMonths, 'cost')],
                            ['name' => 'سعر البيع', 'tone' => 'wheat', 'values' => array_column($costMonths, 'price')],
                        ]"
                        :points="$points"
                        :label="'تكلفة الكيلو وسعر بيعه شهرياً لآخر '.\App\Support\Arabic::count(count($costMonths), 'شهر', 'شهرين', 'أشهر', 'شهراً').'. الأرقام في الجدول تحت الرسم.'"
                    >
                        <details>
                            <summary class="cursor-pointer text-sm font-medium text-crust">الأرقام شهراً بشهر</summary>
                            <x-table class="mt-3">
                                <thead>
                                    <tr>
                                        <th scope="col">الشهر</th>
                                        <th scope="col">تكلفة الكيلو</th>
                                        <th scope="col">سعر البيع</th>
                                        <th scope="col">الهامش</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach (array_reverse($costMonths) as $month)
                                        <tr wire:key="cost-month-{{ $month['from'] }}">
                                            <td class="cell-title">{{ $month['label'] }}</td>
                                            <td data-label="تكلفة الكيلو">{{ $perKilo($month['cost']) }}</td>
                                            <td data-label="سعر البيع">{{ $perKilo($month['price']) }}</td>
                                            <td data-label="الهامش">{{ $margin($month) ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </x-table>
                        </details>
                    </x-chart.lines>
                @endif
            </section>
        @endif

        <x-flour.held :held="$flourHeld" :link="$seesDeposits ? route('flour.deposits') : null" />

        <section class="flex flex-col gap-3" aria-labelledby="shifts-title">
            <h2 id="shifts-title" class="text-lg font-bold">الورديات المفتوحة</h2>

            @if ($openShifts->isEmpty())
                <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا وردية مفتوحة الآن.</p>
            @else
                <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                    @foreach ($openShifts as $openShift)
                        <li wire:key="open-{{ $openShift->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                            <p class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-bold">{{ $openShift->user->name }}</span>
                                <span class="text-sm text-ink-muted">منذ {{ $openShift->opened_at->translatedFormat('j F، H:i') }}</span>
                                @if ($openShift->isLeftOver())
                                    <x-badge tone="danger">من يوم سابق</x-badge>
                                @endif
                            </p>

                            <div class="flex gap-2">
                                <x-button-link :href="route('invoices.index', ['shift' => $openShift->id])" variant="secondary" size="sm">فواتيرها</x-button-link>
                                @if ($canCloseOthers || $openShift->user_id === $user->id)
                                    <x-button-link :href="route('shifts.close', $openShift)" variant="secondary" size="sm">إغلاق</x-button-link>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if ($backup && ! $backup['stale'])
        <p class="text-sm text-ink-muted">آخر نسخة احتياطية {{ $backup['latest']['at']->diffForHumans() }}.</p>
    @endif

    @unless ($canSell || $managesShifts || $seesFigures)
        <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            الشاشات المتاحة لك في القائمة.
        </p>
    @endunless
</div>
