<div class="mx-auto flex max-w-6xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">فواتير الشراء من الموردين. ابحث برقم المخبز أو برقم ورقة المورد.</p>
        <x-button-link :href="route('purchases.create')" class="max-sm:w-full">فاتورة شراء جديدة</x-button-link>
    </div>

    <section class="grid grid-cols-2 gap-3 rounded-lg border border-line bg-surface p-4 md:grid-cols-[minmax(0,1fr)_auto_auto_auto] md:items-end" aria-label="بحث وتصفية">
        <div class="relative col-span-2 md:col-span-1">
            <label for="search" class="mb-2 block text-sm font-medium">بحث</label>
            <input
                id="search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="رقم الفاتورة أو رقم ورقة المورد"
                autocomplete="off"
                dir="auto"
                class="w-full rounded-md border border-line bg-surface px-3 py-2.5 transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none"
            >
        </div>

        <x-form.select name="supplier" label="المورد" wire:model.live="supplier">
            <option value="">الكل</option>
            @foreach ($suppliers as $option)
                <option value="{{ $option->id }}">{{ $option->name }}</option>
            @endforeach
        </x-form.select>

        <x-form.select name="status" label="الحالة" wire:model.live="status">
            <option value="">الكل</option>
            @foreach ($statuses as $option)
                <option value="{{ $option->value }}">{{ $option->label() }}</option>
            @endforeach
        </x-form.select>

        <x-form.select name="kind" label="النوع" wire:model.live="kind">
            <option value="">الكل</option>
            <option value="daily">شراء يومي من الدرج</option>
        </x-form.select>
    </section>

    <p class="text-ink-muted" aria-live="polite">
        <span class="font-medium text-ink">{{ (int) $totals->count > 0 ? \App\Support\Arabic::count((int) $totals->count, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') : 'لا فواتير' }}</span>،
        مجموعها <x-money :amount="$totals->total" class="font-medium text-ink" />،
        والمستحق للموردين منها <x-money :amount="$totals->due" :class="bccomp((string) $totals->due, '0', 2) > 0 ? 'font-medium text-danger-ink' : 'font-medium text-ink'" />
        <span class="text-sm">(دون الملغاة)</span>
    </p>

    <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="search, supplier, status, kind, nextPage, previousPage, gotoPage">
        @if ($purchases->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
                <p class="text-lg font-bold">{{ $filtering ? 'لا نتائج' : 'لا توجد مشتريات بعد' }}</p>
                <p class="mt-1 text-ink-muted">{{ $filtering ? 'جرّب رقماً أو مورداً آخر.' : 'سجّل أول فاتورة شراء فتدخل بنودها المخزن.' }}</p>
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الفاتورة</th>
                        <th scope="col">التاريخ</th>
                        <th scope="col">الإجمالي</th>
                        <th scope="col">المتبقي</th>
                        <th scope="col">الحالة</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($purchases as $purchase)
                        <tr wire:key="purchase-{{ $purchase->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => $purchase->isCancelled()])>
                            <td class="cell-title">
                                <div class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="tabular-nums">مشتريات {{ $purchase->number }}</span>
                                    @if ($purchase->is_daily)
                                        <x-badge tone="warning">شراء يومي: {{ $purchase->recordedBy->name }}</x-badge>
                                    @endif
                                    <span class="font-normal">{{ $purchase->supplier->name }}</span>
                                    @if ($purchase->supplier_reference)
                                        <span dir="ltr" class="text-sm font-normal text-ink-muted">{{ $purchase->supplier_reference }}</span>
                                    @endif
                                </div>
                            </td>
                            <td data-label="التاريخ" class="tabular-nums">{{ $purchase->purchased_on->translatedFormat('j F Y') }}</td>
                            <td data-label="الإجمالي" class="font-medium"><x-money :amount="$purchase->total" /></td>
                            <td data-label="المتبقي"><x-money :amount="$purchase->due()" /></td>
                            <td data-label="الحالة"><x-badge :tone="$purchase->status->tone()">{{ $purchase->status->label() }}</x-badge></td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button-link :href="route('purchases.show', $purchase)" variant="secondary" size="sm">التفاصيل</x-button-link>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>

    <x-pagination :paginator="$purchases" />
</div>
