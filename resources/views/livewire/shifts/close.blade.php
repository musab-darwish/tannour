<div class="mx-auto flex max-w-xl flex-col gap-6">
    @if ($summary)
        {{-- Closed: how it ended. --}}
        @php($comparison = bccomp($summary['difference'], '0', 2))

        <section wire:key="closed-{{ $shift->id }}" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold">وردية #{{ $shift->id }} — {{ $shift->user->name }}</h2>
                <x-badge>مغلقة</x-badge>
            </div>

            <div @class([
                'rounded-md px-4 py-3 text-center',
                'bg-success-soft text-success-ink' => $comparison === 0,
                'bg-danger-soft text-danger-ink' => $comparison < 0,
                'bg-warning-soft text-warning-ink' => $comparison > 0,
            ])>
                <p class="text-sm font-medium">
                    {{ $comparison === 0 ? 'النقد مطابق' : ($comparison < 0 ? 'عجز' : 'زيادة') }}
                </p>
                <p class="text-3xl font-bold"><x-money :amount="ltrim($summary['difference'], '-')" /></p>
            </div>

            <dl class="flex flex-col divide-y divide-line">
                @foreach ([
                    ['النقد عند البدء', $summary['opening']],
                    ['النقد المستلم', $summary['cash_in']],
                    ['المردود نقداً', $summary['cash_refunded']],
                    ['أُضيف إلى الدرج', $summary['drawer_in']],
                    ['سُحب من الدرج', $summary['drawer_out']],
                    ['دُفع لموردين', $summary['suppliers_paid']],
                    ['ردّه موردون', $summary['suppliers_refunded']],
                    ['مصاريف من الدرج', $summary['expenses']],
                    ['سُلف للعمال من الدرج', $summary['advances']],
                    ['النقد المتوقع', $summary['expected']],
                    ['النقد المعدود', $summary['counted']],
                    ['المتروك في الدرج', $summary['cash_left']],
                    ['المُسلَّم', bcsub($summary['counted'], $summary['cash_left'], 2)],
                ] as [$label, $amount])
                    <div class="flex justify-between gap-4 py-2">
                        <dt class="text-ink-muted">{{ $label }}</dt>
                        <dd class="font-medium"><x-money :amount="$amount" /></dd>
                    </div>
                @endforeach
                <div class="flex justify-between gap-4 py-2">
                    <dt class="text-ink-muted">التحويلات ({{ $summary['transfers_count'] }})، خارج الدرج</dt>
                    <dd class="font-medium"><x-money :amount="$summary['transfers_total']" /></dd>
                </div>
                <div class="flex justify-between gap-4 py-2">
                    <dt class="text-ink-muted">الفواتير</dt>
                    <dd class="font-medium tabular-nums">
                        @can('viewAny', \App\Models\Invoice::class)
                            <a href="{{ route('invoices.index', ['shift' => $shift->id]) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $summary['sales_count'] }}</a>
                        @else
                            {{ $summary['sales_count'] }}
                        @endcan
                    </dd>
                </div>
            </dl>

            <p class="text-sm text-ink-muted">
                فُتحت {{ $shift->opened_at->translatedFormat('j F، H:i') }}، وأُغلقت {{ $shift->closed_at->translatedFormat('j F، H:i') }}{{ $shift->wasClosedLate() && ! $shift->wasClosedByAnother() ? '.' : '' }}
                @if ($shift->wasClosedByAnother())
                    بيد {{ $shift->closedBy->name }}.
                @endif
                @if ($shift->wasClosedLate())
                    كُتب وقت الإغلاق باليد، وسُجّل {{ $shift->updated_at->translatedFormat('j F، H:i') }}.
                @endif
                @if ($shift->wasClosedByAnother() || $shift->wasClosedLate())
                    السبب: {{ $shift->close_note }}
                @endif
            </p>

            <x-button-link :href="route('shift')">رجوع إلى الوردية</x-button-link>
        </section>
    @else
        <form wire:submit="review" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <div>
                <h2 class="text-lg font-bold">إغلاق وردية #{{ $shift->id }}@unless ($isOwn) — {{ $shift->user->name }}@endunless</h2>
                <p class="mt-1 text-ink-muted">
                    فُتحت {{ $shift->opened_at->translatedFormat('l j F، H:i') }}.
                    {{ $endedEarlier ? 'اكتب النقد كما عُدّ عند انتهائها' : 'عُدّ النقد الموجود في الدرج كله واكتبه كما هو' }}؛ يظهر المتوقع والفرق بعد الإغلاق.
                </p>
            </div>

            @unless ($isOwn)
                <p role="note" class="rounded-md bg-warning-soft px-3 py-2.5 text-sm text-warning-ink">
                    هذه وردية {{ $shift->user->name }}. إغلاقها يُسجَّل باسمك مع السبب.
                    {{-- A shift that outlived an outage is covered by the note below. --}}
                    @unless ($shift->isLeftOver())
                        وإن كتب فيها مبيعات في دفتر الانقطاع فليُدخلها قبل الإغلاق: بعده لا تدخلها، ويظهر نقدها زيادة.
                    @endunless
                </p>
            @endunless

            @if ($shift->isLeftOver() || $endedEarlier)
                {{-- Left open, maybe by an outage: its paper book goes in only while it is open. --}}
                <p role="note" class="rounded-md bg-warning-soft px-3 py-2.5 text-sm text-warning-ink">
                    @if ($isOwn)
                        {{ $shift->isLeftOver() ? 'ورديتك مفتوحة منذ يوم سابق. ' : '' }}إن كتبتَ فيها مبيعات في دفتر الانقطاع
                        <a href="{{ route('sell.paper') }}" wire:navigate class="font-medium underline underline-offset-4">فأدخلها أولاً</a>:
                        بعد الإغلاق لا تدخلها، ويظهر نقدها زيادة.
                    @else
                        {{ $shift->isLeftOver() ? 'الوردية مفتوحة منذ يوم سابق. ' : '' }}إن كتب {{ $shift->user->name }} فيها مبيعات في دفتر الانقطاع فليُدخلها أولاً: بعد الإغلاق لا تدخلها، ويظهر نقدها زيادة.
                    @endif
                </p>
            @endif

            @if ($reviewing)
                {{-- Step two: say exactly what will happen, before it becomes final. --}}
                <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-wheat-soft p-4">
                    <p class="leading-relaxed">
                        ستُغلق الوردية
                        @if ($endedAt)
                            بوقت <span class="font-bold tabular-nums">{{ $endedAt->translatedFormat('l j F، H:i') }}</span>،
                        @endif
                        بنقد معدود <x-money :amount="$countedCash" class="font-bold" />،
                        يُترك منه في الدرج <x-money :amount="$cashLeft" class="font-bold" />
                        ويُسلَّم <x-money :amount="$handedOver" class="font-bold" />.
                    </p>
                    <p class="text-sm font-medium">لا يمكن تعديل الوردية بعد إغلاقها.</p>

                    <div class="flex gap-2 *:flex-1">
                        <x-button wire:click="close" wire:loading.attr="disabled" wire:target="close">تأكيد الإغلاق</x-button>
                        <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
                    </div>
                </div>
            @else
                {{-- The internet was down when it ended, or it was forgotten: folded away until needed. --}}
                <div class="flex flex-col gap-4 rounded-md border border-line p-3 sm:p-4">
                    <label class="flex cursor-pointer items-center justify-between gap-3">
                        <span>
                            <span class="block font-medium">انتهت الوردية قبل الآن</span>
                            <span class="block text-sm text-ink-muted">انقطع الإنترنت فلم تُغلق في وقتها، أو نُسي إغلاقها.</span>
                        </span>
                        <input type="checkbox" wire:model.live="endedEarlier" class="size-5 shrink-0 accent-crust">
                    </label>

                    @if ($endedEarlier)
                        <div @class(['grid animate-fade-in gap-4', 'sm:grid-cols-2' => $days === []]) wire:key="ended-earlier">
                            @if ($days !== [])
                                <x-form.select name="day" label="يوم الانتهاء" wire:model.live="day" :hint="$endedAt ? 'تُغلق بتاريخ '.$endedAt->translatedFormat('l j F، H:i').'.' : 'ما بعد منتصف الليل يتبع اليوم الذي بدأ قبله.'">
                                    <option value="">اختر...</option>
                                    @foreach ($days as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </x-form.select>
                            @endif
                            <x-form.input name="time" label="ساعة الانتهاء" type="time" hint="حين سُلّم الدرج، بعد آخر بيع." blur ltr />
                        </div>
                    @endif
                </div>

                <x-form.input name="countedCash" :label="$endedEarlier ? 'النقد الذي عُدّ عند انتهائها (شيكل)' : 'النقد المعدود في الدرج (شيكل)'" :hint="$endedEarlier ? 'ما كان في الدرج في تلك الساعة، لا ما بيع بعدها.' : null" inputmode="decimal" autocomplete="off" placeholder="0.00" autofocus live ltr />

                <x-form.input
                    name="cashLeft"
                    :label="$endedEarlier ? 'المتروك في الدرج وقتها للوردية التالية (شيكل)' : 'المتروك في الدرج للوردية التالية (شيكل)'"
                    hint="الفكّة التي تبقى في الدرج بعد تسليم الإيراد. صفر إن سُلّم كله."
                    inputmode="decimal"
                    autocomplete="off"
                    placeholder="0.00"
                    live
                    ltr
                />

                @if ($handedOver !== null && bccomp($handedOver, '0', 2) >= 0)
                    <p class="animate-fade-in text-sm">يُسلَّم: <x-money :amount="$handedOver" class="font-bold" /></p>
                @endif

                <x-form.input
                    name="note"
                    :label="match (true) { ! $isOwn => 'سبب إغلاق وردية موظف آخر', $endedEarlier => 'سبب الإغلاق المتأخر', default => 'ملاحظة (اختياري)' }"
                    :placeholder="match (true) { $endedEarlier => 'مثلاً: انقطع الإنترنت', ! $isOwn => 'مثلاً: نسي الإغلاق قبل الخروج', default => '' }"
                    autocomplete="off"
                />

                <x-form.actions>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                    <x-button-link :href="route('shift')" variant="secondary">رجوع</x-button-link>
                </x-form.actions>
            @endif
        </form>
    @endif
</div>
