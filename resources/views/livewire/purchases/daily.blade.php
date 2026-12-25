@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-3xl flex-col gap-5">
    @if ($shift === null || $inDrawer === null)
        <div class="flex flex-col items-start gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <p class="font-medium">
                {{ $shift === null ? 'لا وردية مفتوحة لك.' : 'ورديتك مفتوحة منذ يوم سابق.' }}
                الشراء اليومي يُدفع من درج ورديتك، فافتحها أولاً أو أغلق القديمة.
            </p>
            <x-button-link :href="route('shift')">إلى الوردية</x-button-link>
        </div>
    @elseif ($preview)
        {{-- Step two: what leaves the drawer, before it does. --}}
        <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="review-title">
            <h2 id="review-title" class="text-lg font-bold">مراجعة الشراء</h2>

            <p class="leading-relaxed">
                شراء من {{ $suppliers->firstWhere('id', (int) $supplierId)?->name }} بـ
                <x-money :amount="$preview['total']" class="font-bold" />،
                يُدفع الآن من درجك، فيبقى فيه <x-money :amount="bcsub($inDrawer, $preview['total'], 2)" class="font-bold" />.
            </p>

            <ul class="flex flex-col divide-y divide-line rounded-md border border-line px-3">
                @foreach ($preview['lines'] as $line)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                        <span class="font-medium">{{ $line['material']->name }}</span>
                        <span class="flex flex-wrap items-baseline gap-x-3">
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($line['quantity']) }}</span> {{ $line['material']->unit->symbol() }}</span>
                            <x-money :amount="$line['total']" class="font-bold" />
                        </span>
                    </li>
                @endforeach
            </ul>

            <p class="text-sm text-ink-muted">تدخل الكميات المخزن، ويرى المحاسب الشراء في المشتريات. لا يُعدَّل بعد تسجيله.</p>

            <x-form.actions>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">شراء ودفع</x-button>
                <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
            </x-form.actions>
        </section>
    @else
        <p class="rounded-md bg-wheat-soft px-4 py-3 leading-relaxed">
            شراء صغير يُدفع فوراً من درج ورديتك: في درجك الآن <x-money :amount="$inDrawer" class="font-bold" />،
            وأقصى شراء <x-money :amount="$limit" class="font-bold" />. الأكبر يسجّله المحاسب.
        </p>

        <form wire:submit="review" class="flex flex-col gap-5" novalidate>
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="from-title">
                <h2 id="from-title" class="text-lg font-bold">من أين اشتريت</h2>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-form.select name="supplierId" label="المورد" wire:model="supplierId" hint="إن لم يكن في القائمة: «مشتريات نقدية متفرقة».">
                        <option value="">اختر...</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </x-form.select>

                    <x-form.input name="supplierReference" label="رقم الإيصال (اختياري)" autocomplete="off" ltr />
                </div>
            </section>

            @include('livewire.partials.purchase-lines')

            <x-form.actions>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                <x-button-link :href="route('shift')" variant="secondary">رجوع</x-button-link>
            </x-form.actions>
        </form>
    @endif

    @if ($bought->isNotEmpty())
        <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="bought-title">
            <h2 id="bought-title" class="text-lg font-bold">ما اشتريته في هذه الوردية</h2>

            <ul class="flex flex-col divide-y divide-line">
                @foreach ($bought as $purchase)
                    <li wire:key="bought-{{ $purchase->id }}" class="flex flex-col gap-1 py-2.5 first:pt-0 last:pb-0">
                        <p class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <span class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-bold">{{ $purchase->supplier->name }}</span>
                                <span class="text-sm text-ink-muted tabular-nums">{{ $purchase->created_at?->format('H:i') }}</span>
                                @if ($purchase->supplier_reference)
                                    <span class="text-sm text-ink-muted">إيصال <span dir="ltr" class="tabular-nums">{{ $purchase->supplier_reference }}</span></span>
                                @endif
                                @if ($purchase->status === \App\Enums\InvoiceStatus::Cancelled)
                                    <x-badge tone="danger">ملغى</x-badge>
                                @endif
                            </span>
                            <x-money :amount="$purchase->total" class="font-medium" />
                        </p>
                        <p class="text-sm text-ink-muted">
                            @foreach ($purchase->items as $item)
                                <span class="whitespace-nowrap">{{ $item->material->name }} <span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($item->quantity) }}</span> {{ $item->material->unit->symbol() }}</span>@if (! $loop->last)، @endif
                            @endforeach
                        </p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
