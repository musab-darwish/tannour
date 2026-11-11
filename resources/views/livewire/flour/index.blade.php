<div class="mx-auto flex max-w-4xl flex-col gap-6" wire:poll.30s>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">الزبون يُحضر طحينه، ويأخذ خبزاً بوزنه، ويدفع أجرة الخبز فقط.</p>

        @if ($canReceive)
            <x-button-link :href="route('flour.receive')" class="max-sm:w-full">استلام طحين</x-button-link>
        @endif
    </div>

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
