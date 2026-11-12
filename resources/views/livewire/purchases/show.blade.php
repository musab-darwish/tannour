@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-3xl flex-col gap-5">
    @if ($purchase->isCancelled())
        <div role="note" class="rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">ملغاة</p>
            <p class="mt-1">
                ألغاها {{ $purchase->cancelledBy?->name }} في {{ $purchase->cancelled_at->translatedFormat('j F Y، H:i') }}.
                السبب: {{ $purchase->cancelled_reason }}
            </p>
        </div>
    @endif

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-2xl font-bold tabular-nums">مشتريات {{ $purchase->number }}</h2>
            <x-badge :tone="$purchase->status->tone()">{{ $purchase->status->label() }}</x-badge>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-ink-muted">المورد</dt>
                <dd class="font-medium">{{ $purchase->supplier->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">تاريخ الشراء</dt>
                <dd class="font-medium tabular-nums">{{ $purchase->purchased_on->translatedFormat('j F Y') }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">ورقة المورد</dt>
                <dd class="font-medium">
                    @if ($purchase->supplier_reference)
                        <span dir="ltr">{{ $purchase->supplier_reference }}</span>
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">سجّلها</dt>
                <dd class="font-medium">{{ $purchase->recordedBy->name }}، <span class="tabular-nums">{{ $purchase->created_at->translatedFormat('j F، H:i') }}</span></dd>
            </div>
        </dl>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="items-title">
        <h2 id="items-title" class="text-lg font-bold">البنود</h2>

        <x-table>
            <thead>
                <tr>
                    <th scope="col">المادة</th>
                    <th scope="col">الكمية</th>
                    <th scope="col">سعر الوحدة</th>
                    <th scope="col">الإجمالي</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($purchase->items as $item)
                    <tr wire:key="item-{{ $item->id }}">
                        <td class="cell-title">
                            <a href="{{ route('materials.show', $item->material) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $item->material->name }}</a>
                        </td>
                        <td data-label="الكمية"><span><span dir="ltr" class="tabular-nums">{{ $trim($item->quantity) }}</span> {{ $item->material->unit->symbol() }}</span></td>
                        <td data-label="سعر الوحدة">
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($item->unit_price) }}</span> {{ \App\Support\Money::symbol() }} {{ $item->material->unit->perLabel() }}</span>
                        </td>
                        <td data-label="الإجمالي" class="font-medium"><x-money :amount="$item->total" /></td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5" aria-label="المبالغ">
        <dl class="flex flex-col gap-2">
            <div class="flex items-baseline justify-between">
                <dt class="text-lg font-medium">الإجمالي</dt>
                <dd><x-money :amount="$purchase->total" class="text-2xl font-bold" /></dd>
            </div>
            <div class="flex items-baseline justify-between text-ink-muted">
                <dt>المدفوع</dt>
                <dd><x-money :amount="$purchase->paid" /></dd>
            </div>
            @unless ($purchase->isCancelled())
                <div class="flex items-baseline justify-between">
                    <dt class="font-medium">المتبقي للمورد</dt>
                    <dd><x-money :amount="$purchase->due()" :class="bccomp($purchase->due(), '0', 2) > 0 ? 'font-bold text-danger-ink' : 'font-bold'" /></dd>
                </div>
            @endunless
        </dl>
    </section>

    <div class="flex">
        <x-button-link :href="route('purchases.index')" variant="secondary" class="max-sm:w-full">رجوع إلى المشتريات</x-button-link>
    </div>
</div>
