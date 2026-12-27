<div class="mx-auto flex max-w-xl flex-col gap-6">
    @if ($shift)
        <section wire:key="shift-{{ $shift->id }}" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold">وردية #{{ $shift->id }}</h2>
                <x-badge :tone="$shift->isLeftOver() ? 'danger' : 'success'">مفتوحة</x-badge>
            </div>

            {{-- A shift from an earlier day was never closed: a power cut, or forgotten. --}}
            @if ($shift->isLeftOver())
                <div role="alert" class="rounded-md bg-danger-soft px-3 py-2.5 text-sm text-danger-ink">
                    <p class="font-medium">هذه الوردية مفتوحة منذ {{ $shift->opened_at->translatedFormat('l j F') }} ولم تُغلق.</p>
                    <p class="mt-1">ربما انقطعت الكهرباء أو نُسي إغلاقها. تُغلق بعدّ النقد الموجود قبل أي بيع نقدي جديد.</p>
                </div>
            @endif

            <dl class="grid grid-cols-2 gap-4">
                <div class="flex flex-col gap-1">
                    <dt class="text-sm text-ink-muted">فُتحت</dt>
                    <dd class="font-medium tabular-nums">{{ $shift->opened_at->translatedFormat('j F، H:i') }}</dd>
                    <dd class="text-sm text-ink-muted">{{ $shift->opened_at->gt(now()->subMinute()) ? 'الآن' : $shift->opened_at->diffForHumans() }}</dd>
                    @if ($shift->wasOpenedLate())
                        <dd class="text-sm text-ink-muted">كُتب وقتها باليد، وسُجّلت الساعة <span class="tabular-nums">{{ $shift->created_at->format('H:i') }}</span></dd>
                    @endif
                </div>
                <div class="flex flex-col gap-1">
                    <dt class="text-sm text-ink-muted">النقد عند البدء</dt>
                    <dd class="text-2xl font-bold"><x-money :amount="$shift->opening_cash" /></dd>
                </div>
            </dl>

            {{-- Opened after an outage: its first sales are still in the paper book. --}}
            @if ($shift->wasOpenedLate())
                @can(\App\Enums\Permission::CreateSales->value)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-wheat-soft px-3 py-2.5 text-sm">
                        <p>أدخل أوراق الدفتر قبل عدّ الخبز وقبل إغلاق الوردية.</p>
                        <x-button-link :href="route('sell.paper')" variant="secondary" size="sm">مبيعات الدفتر</x-button-link>
                    </div>
                @endcan
            @endif

            {{-- Opened at the ordinary time by mistake, with sales in the book from before it. --}}
            @if ($correctingStart)
                <form wire:submit="correctStart" wire:key="correct-start" class="flex animate-fade-in flex-col gap-4 rounded-md border border-line p-3 sm:p-4" novalidate>
                    <div>
                        <h3 class="font-bold">تصحيح بدء الوردية</h3>
                        <p class="mt-1 text-sm text-ink-muted">بدأتَ البيع من الدفتر قبل أن تفتحها؟ اكتب ساعة بدئك، والنقد الذي كان في الدرج قبل أول بيع.</p>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-form.input name="startTime" label="ساعة البدء" type="time" hint="قبل أول ورقة في الدفتر." ltr />
                        <x-form.input
                            name="openingCash"
                            label="النقد قبل أول بيع (شيكل)"
                            :hint="'كتبتَ عند الفتح '.\App\Support\Money::display($shift->opening_cash).'. إن كان فيها نقد الدفتر، فاكتب المبلغ بدونه.'"
                            inputmode="decimal"
                            autocomplete="off"
                            placeholder="0.00"
                            ltr
                        />
                    </div>
                    <x-form.input name="startReason" label="السبب" autocomplete="off" maxlength="200" placeholder="مثلاً: انقطع الإنترنت" />
                    <div class="flex flex-wrap gap-2">
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="correctStart">حفظ التصحيح</x-button>
                        <x-button type="button" variant="secondary" wire:click="toggleCorrection">تراجع</x-button>
                    </div>
                </form>
            @else
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 text-sm">
                    <p class="text-ink-muted">{{ $shift->wasOpenedLate() ? 'ساعة البدء أو النقد خطأ؟' : 'بعتَ من الدفتر قبل فتح الوردية؟' }}</p>
                    <x-button type="button" variant="secondary" size="sm" wire:click="toggleCorrection">تصحيح وقت البدء</x-button>
                </div>
            @endif

            <x-button-link :href="route('shifts.close', $shift)" variant="secondary">إغلاق الوردية</x-button-link>
        </section>

        {{-- Cash handed over or added during the shift, so the closing count still balances. --}}
        @unless ($shift->isLeftOver())
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="drawer-title">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="drawer-title" class="text-lg font-bold">حركات الدرج</h2>
                        <p class="mt-1 text-sm text-ink-muted">نقد يُسلَّم لصاحب المخبز أثناء الوردية، أو فكّة تُضاف. الخطأ يُصحَّح بحركة معاكسة.</p>
                    </div>
                    @can(\App\Enums\Permission::RecordDailyPurchases->value)
                        {{-- A small buy paid out of this drawer, recorded as a purchase. --}}
                        <x-button-link :href="route('purchases.daily')" variant="secondary" size="sm" class="max-sm:w-full">شراء يومي</x-button-link>
                    @endcan
                </div>

                <form wire:submit="moveCash" class="flex flex-col gap-4" novalidate>
                    <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="نوع الحركة">
                        @foreach (\App\Enums\DrawerDirection::cases() as $option)
                            <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                                <input type="radio" wire:model.live="drawerDirection" value="{{ $option->value }}" class="sr-only">
                                {{ $option->label() }}
                            </label>
                        @endforeach
                    </div>

                    <div class="grid gap-4 sm:grid-cols-[10rem_minmax(0,1fr)]">
                        <x-form.input name="drawerAmount" label="المبلغ (شيكل)" inputmode="decimal" autocomplete="off" placeholder="0.00" ltr />
                        <x-form.input name="drawerNote" label="السبب" autocomplete="off" :placeholder="$drawerDirection === 'out' ? 'مثلاً: تسليم لصاحب المخبز' : 'مثلاً: فكّة من صاحب المخبز'" />
                    </div>

                    <div class="flex">
                        <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="moveCash" class="max-sm:w-full">تسجيل</x-button>
                    </div>
                </form>

                @if ($movements->isNotEmpty())
                    <ul class="flex flex-col divide-y divide-line border-t border-line">
                        @foreach ($movements as $movement)
                            <li wire:key="move-{{ $movement->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                                <p>
                                    <span @class(['font-bold', 'text-danger-ink' => $movement->direction === \App\Enums\DrawerDirection::Out, 'text-success-ink' => $movement->direction === \App\Enums\DrawerDirection::In])>
                                        {{ $movement->direction === \App\Enums\DrawerDirection::Out ? '−' : '+' }}{{ \App\Support\Money::display($movement->amount) }}
                                    </span>
                                    <span class="text-ink-muted">{{ $movement->note }}</span>
                                </p>
                                <p class="text-sm text-ink-muted">{{ $movement->recordedBy->name }}، <span class="tabular-nums">{{ $movement->created_at->format('H:i') }}</span></p>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($supplierPayments->isNotEmpty())
                    <ul class="flex flex-col divide-y divide-line border-t border-line" aria-label="دُفع لموردين من الدرج">
                        @foreach ($supplierPayments as $payment)
                            <li wire:key="supplier-payment-{{ $payment->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                                <p>
                                    <span class="font-bold text-danger-ink">−{{ \App\Support\Money::display($payment->amount) }}</span>
                                    <span class="text-ink-muted">دُفع للمورد {{ $payment->supplier->name }}</span>
                                </p>
                                <p class="text-sm text-ink-muted">{{ $payment->recordedBy->name }}، <span class="tabular-nums">{{ $payment->paid_at->format('H:i') }}</span></p>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($drawerExpenses->isNotEmpty())
                    <ul class="flex flex-col divide-y divide-line border-t border-line" aria-label="مصاريف من الدرج">
                        @foreach ($drawerExpenses as $expense)
                            <li wire:key="drawer-expense-{{ $expense->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                                <p>
                                    <span class="font-bold text-danger-ink">−{{ \App\Support\Money::display($expense->amount) }}</span>
                                    <span class="text-ink-muted">مصروف {{ $expense->category->name }}</span>
                                </p>
                                <p class="text-sm text-ink-muted">{{ $expense->recordedBy->name }}، <span class="tabular-nums">{{ $expense->created_at->format('H:i') }}</span></p>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($drawerAdvances->isNotEmpty())
                    <ul class="flex flex-col divide-y divide-line border-t border-line" aria-label="سُلف للعمال من الدرج">
                        @foreach ($drawerAdvances as $advance)
                            <li wire:key="drawer-advance-{{ $advance->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                                <p>
                                    <span class="font-bold text-danger-ink">−{{ \App\Support\Money::display($advance->amount) }}</span>
                                    <span class="text-ink-muted">سلفة {{ $advance->worker->name }}</span>
                                </p>
                                <p class="text-sm text-ink-muted">{{ $advance->recordedBy->name }}، <span class="tabular-nums">{{ $advance->created_at->format('H:i') }}</span></p>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($supplierRefunds->isNotEmpty())
                    <ul class="flex flex-col divide-y divide-line border-t border-line" aria-label="ردّه موردون إلى الدرج">
                        @foreach ($supplierRefunds as $refund)
                            <li wire:key="supplier-refund-{{ $refund->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                                <p>
                                    <span class="font-bold text-success-ink">+{{ \App\Support\Money::display($refund->amount) }}</span>
                                    <span class="text-ink-muted">ردّه المورد {{ $refund->supplier->name }} (إلغاء مشتريات {{ $refund->purchase->number }})</span>
                                </p>
                                <p class="text-sm text-ink-muted tabular-nums">{{ $refund->received_at->format('H:i') }}</p>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endunless
    @else
        <form wire:submit="open" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <div>
                <h2 class="text-lg font-bold">لا توجد وردية مفتوحة</h2>
                <p class="mt-1 text-ink-muted">افتح وردية قبل البيع النقدي. كل نقد يدخل الدرج أو يخرج منه يُحسب عليها حتى إغلاقها.</p>
            </div>

            {{-- Handing over the drawer: what the last shift left, to compare with what is found. --}}
            @if ($lastClosed)
                <p class="rounded-md bg-wheat-soft px-3 py-2.5 text-sm">
                    عند إغلاق آخر وردية ({{ $lastClosed->user->name }}، {{ $lastClosed->closed_at->translatedFormat('j F، H:i') }})
                    تُرك في الدرج <x-money :amount="$lastClosed->cash_left" class="font-bold" />.
                </p>
            @endif

            {{-- The internet was down when work began: folded away until needed. --}}
            <div class="flex flex-col gap-4 rounded-md border border-line p-3 sm:p-4">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span>
                        <span class="block font-medium">بدأتُ البيع قبل الآن</span>
                        <span class="block text-sm text-ink-muted">انقطع الإنترنت فلم تُفتح الوردية، والمبيعات في الدفتر.</span>
                    </span>
                    <input type="checkbox" wire:model.live="startedEarlier" class="size-5 shrink-0 accent-crust">
                </label>

                @if ($startedEarlier)
                    <div class="grid animate-fade-in gap-4 sm:grid-cols-[10rem_minmax(0,1fr)]" wire:key="started-earlier">
                        <x-form.input name="startTime" label="ساعة البدء" type="time" hint="قبل أول ورقة في الدفتر." ltr />
                        <x-form.input name="startReason" label="السبب" autocomplete="off" maxlength="200" placeholder="مثلاً: انقطع الإنترنت" />
                    </div>
                @endif
            </div>

            <div class="flex flex-col gap-2">
                <x-form.input
                    name="openingCash"
                    :label="$startedEarlier ? 'النقد في الدرج قبل أول بيع (شيكل)' : 'النقد في الدرج الآن (شيكل)'"
                    :hint="$startedEarlier
                        ? 'لا تعدّ نقد مبيعات الدفتر: يُحسب وحده حين تُدخل أوراقه.'
                        : 'عُدّ النقد الموجود في الدرج قبل البدء، واكتب صفراً إن كان فارغاً.'"
                    inputmode="decimal"
                    autocomplete="off"
                    placeholder="0.00"
                    autofocus
                    live
                    ltr
                />

                @if ($handoverDifference !== null)
                    @php($comparison = bccomp($handoverDifference, '0', 2))
                    <p
                        role="status"
                        wire:key="handover-{{ $comparison }}"
                        @class([
                            'animate-fade-in rounded-md px-3 py-2 text-sm font-medium',
                            'bg-success-soft text-success-ink' => $comparison === 0,
                            'bg-warning-soft text-warning-ink' => $comparison !== 0,
                        ])
                    >
                        @if ($comparison === 0)
                            مطابق لما تُرك في الدرج عند إغلاق آخر وردية.
                        @elseif ($comparison < 0)
                            أقل مما تُرك في الدرج عند إغلاق آخر وردية بـ <x-money :amount="ltrim($handoverDifference, '-')" />.
                        @else
                            أكثر مما تُرك في الدرج عند إغلاق آخر وردية بـ <x-money :amount="$handoverDifference" />.
                        @endif
                    </p>
                @endif
            </div>

            <x-form.actions>
                <x-button type="submit" size="lg" wire:loading.attr="disabled" wire:target="open">فتح الوردية</x-button>
            </x-form.actions>
        </form>
    @endif

    {{-- For whoever may close a colleague's shift: the ones still open. --}}
    @if ($othersOpen->isNotEmpty())
        <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="others-title">
            <h2 id="others-title" class="text-lg font-bold">ورديات مفتوحة لموظفين آخرين</h2>

            <ul class="flex flex-col divide-y divide-line">
                @foreach ($othersOpen as $other)
                    <li wire:key="other-{{ $other->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-2.5 first:pt-0 last:pb-0">
                        <p class="flex flex-wrap items-baseline gap-x-2">
                            <span class="font-bold">{{ $other->user->name }}</span>
                            <span class="text-sm text-ink-muted">منذ {{ $other->opened_at->translatedFormat('l j F، H:i') }}</span>
                            @if ($other->isLeftOver())
                                <x-badge tone="danger">من يوم سابق</x-badge>
                            @endif
                        </p>

                        <x-button-link :href="route('shifts.close', $other)" variant="secondary" size="sm">إغلاق</x-button-link>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
