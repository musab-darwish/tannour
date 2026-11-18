{{-- Invoices this order had and lost: delivered once, the invoice cancelled, the order ready again. --}}
@if ($invoices->isNotEmpty())
    <section class="flex flex-col gap-2 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="cancelled-invoices-title">
        <h2 id="cancelled-invoices-title" class="font-bold">فواتير سابقة أُلغيت</h2>
        <ul class="flex flex-col divide-y divide-line">
            @foreach ($invoices as $cancelled)
                <li wire:key="cancelled-invoice-{{ $cancelled->id }}" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-2 text-sm">
                    <a href="{{ route('invoices.show', $cancelled) }}" wire:navigate class="font-medium text-crust underline-offset-4 hover:underline">
                        الفاتورة <span class="tabular-nums">{{ $cancelled->number }}</span>
                    </a>
                    <span class="text-ink-muted">
                        ألغاها {{ $cancelled->cancelledBy?->name }}، <span class="tabular-nums">{{ $cancelled->cancelled_at?->translatedFormat('j F، H:i') }}</span>: {{ $cancelled->cancelled_reason }}
                    </span>
                </li>
            @endforeach
        </ul>
    </section>
@endif
