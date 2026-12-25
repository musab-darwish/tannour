<div class="mx-auto flex max-w-4xl flex-col gap-6" wire:poll.30s>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">الزبون يُحضر طحينه، ويأخذ خبزاً بوزنه، ويدفع أجرة الخبز فقط.</p>

        <div class="flex flex-wrap gap-2 max-sm:w-full max-sm:*:flex-1">
            <x-button-link :href="route('flour.deposits')" variant="secondary">كل الإيداعات</x-button-link>
            @if ($canReceive)
                <x-button-link :href="route('flour.receive')">استلام طحين</x-button-link>
            @endif
        </div>
    </div>

    @if ($staleCount > 0)
        <a
            href="{{ route('flour.deposits', ['stale' => 1]) }}"
            wire:navigate
            class="flex animate-fade-in flex-wrap items-center justify-between gap-2 rounded-md bg-warning-soft px-4 py-3 text-warning-ink transition-colors hover:bg-warning-soft/70"
        >
            <span>
                <span class="font-bold">أرصدة راكدة (<span class="tabular-nums">{{ $staleCount }}</span>):</span>
                لم يُسحب منها خبز منذ {{ \App\Support\Arabic::count((int) $staleDays, 'يوم واحد', 'يومين', 'أيام', 'يوماً') }} أو أكثر.
            </span>
            <span class="font-medium underline-offset-4">عرضها</span>
        </a>
    @endif

    {{-- A customer back for bread: find the deposit by receipt, phone or name. --}}
    <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="find-title">
        <label id="find-title" for="search" class="text-lg font-bold">سحب خبز: ابحث عن الإيصال</label>
        <input
            id="search"
            type="search"
            wire:model.live.debounce.300ms="search"
            placeholder="رقم الإيصال أو جوال الزبون أو اسمه"
            autocomplete="off"
            dir="auto"
            class="w-full rounded-md border border-line bg-surface px-4 py-3 transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none"
        >

        @if ($found !== null)
            @if ($found->isEmpty())
                <p class="animate-fade-in text-ink-muted">لا إيصال يطابق البحث.</p>
            @else
                <ul class="flex animate-fade-in flex-col divide-y divide-line" aria-label="نتائج البحث">
                    @foreach ($found as $deposit)
                        <li wire:key="found-{{ $deposit->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                            <p class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-bold tabular-nums">إيصال {{ $deposit->receipt_number }}</span>
                                <span>{{ $deposit->customer->name }}</span>
                                <span dir="ltr" class="text-sm text-ink-muted tabular-nums">{{ $deposit->customer->phone }}</span>
                                <x-badge :tone="$deposit->status->tone()">{{ $deposit->status->label() }}</x-badge>
                                @if ($deposit->isActive())
                                    <span class="font-medium">الرصيد <span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($deposit->bread_kg_remaining) }}</span> كغ</span>
                                @endif
                            </p>

                            <x-button-link :href="route('flour.show', $deposit)" :variant="$deposit->isActive() ? 'primary' : 'secondary'" size="sm">
                                {{ $deposit->isActive() && $canReceive ? 'سحب' : 'عرض' }}
                            </x-button-link>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </section>

    @foreach ([
        ['title' => 'بانتظار الفحص', 'deposits' => $pending, 'empty' => 'لا طحين بانتظار الفحص.', 'action' => $canInspect ? 'فحص' : 'عرض'],
        ['title' => 'مقبول بانتظار الدفع', 'deposits' => $accepted, 'empty' => 'لا طحين بانتظار الدفع.', 'action' => $canReceive ? 'دفع الأجرة' : 'عرض'],
    ] as $list)
        <section class="flex flex-col gap-3" aria-label="{{ $list['title'] }}">
            <h2 class="text-lg font-bold">
                {{ $list['title'] }}
                @if ($list['deposits']->isNotEmpty())
                    <span class="text-ink-muted tabular-nums">({{ $list['deposits']->count() }})</span>
                @endif
            </h2>

            @if ($list['deposits']->isEmpty())
                <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">{{ $list['empty'] }}</p>
            @else
                <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                    @foreach ($list['deposits'] as $deposit)
                        <li wire:key="deposit-{{ $deposit->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                            <p class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-bold tabular-nums">إيصال {{ $deposit->receipt_number }}</span>
                                <span>{{ $deposit->customer->name }}</span>
                                <span class="text-ink-muted"><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($deposit->flour_kg) }}</span> كغ</span>
                                <span class="text-sm text-ink-muted">{{ $deposit->received_at->diffForHumans() }}</span>
                            </p>

                            <x-button-link :href="route('flour.show', $deposit)" variant="secondary" size="sm">{{ $list['action'] }}</x-button-link>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach
</div>
