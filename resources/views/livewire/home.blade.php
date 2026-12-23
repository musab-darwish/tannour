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
                <h2 id="today-title" class="text-lg font-bold">اليوم</h2>
                <a href="{{ route('invoices.index', ['day' => \App\Support\WorkDay::today()->toDateString()]) }}" wire:navigate class="text-sm text-crust underline-offset-4 hover:underline">فواتير اليوم</a>
            </div>

            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                @php
                    $invoices = fn (int $count): string => match (true) {
                        $count === 0 => 'لا فواتير',
                        $count === 1 => 'فاتورة واحدة',
                        $count === 2 => 'فاتورتان',
                        $count <= 10 => $count.' فواتير',
                        default => $count.' فاتورة',
                    };
                @endphp
                @foreach ([
                    ['المبيعات', $today['sales_total'], $invoices($today['sales_count'])],
                    ['نقداً', $today['cash'], 'بعد المردود'],
                    ['تحويلات', $today['transfers'], 'بعد المردود'],
                    ['خصومات', $today['discounts_total'], $invoices($today['discounts_count'])],
                ] as [$label, $amount, $note])
                    <div class="rounded-lg border border-line bg-surface p-4">
                        <dt class="text-sm text-ink-muted">{{ $label }}</dt>
                        <dd class="mt-1 text-xl font-bold sm:text-2xl"><x-money :amount="$amount" /></dd>
                        <dd class="text-sm text-ink-muted">{{ $note }}</dd>
                    </div>
                @endforeach
            </dl>

            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                <div class="rounded-lg border border-line bg-surface p-4">
                    <dt class="text-sm text-ink-muted">الخبز المخبوز</dt>
                    <dd class="mt-1 text-xl font-bold sm:text-2xl">{{ \App\Support\Numbers::ltr(\App\Support\Numbers::trimDecimal($today['bread'])) }} <span class="text-base font-medium">كغ</span></dd>
                    <dd class="text-sm text-ink-muted">
                        @if ($today['pending_batches'] > 0)
                            <span class="text-warning-ink">{{ match (true) { $today['pending_batches'] === 1 => 'دفعة تنتظر', $today['pending_batches'] === 2 => 'دفعتان تنتظران', $today['pending_batches'] <= 10 => $today['pending_batches'].' دفعات تنتظر', default => $today['pending_batches'].' دفعة تنتظر' } }} التأكيد</span>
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
                    <dd class="text-sm text-ink-muted">{{ match ($openShifts->count()) { 0 => 'لا وردية مفتوحة', 1 => 'وردية مفتوحة واحدة', 2 => 'ورديتان مفتوحتان', default => $openShifts->count().' ورديات مفتوحة' } }}</dd>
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
                    {{ match ($today['cancelled_count']) { 1 => 'أُلغيت اليوم فاتورة واحدة.', 2 => 'أُلغيت اليوم فاتورتان.', default => 'أُلغيت اليوم '.$today['cancelled_count'].($today['cancelled_count'] <= 10 ? ' فواتير.' : ' فاتورة.') } }}
                    <a href="{{ route('invoices.index', ['status' => 'cancelled']) }}" wire:navigate class="font-medium underline underline-offset-4">عرضها</a>
                </p>
            @endif
        </section>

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
