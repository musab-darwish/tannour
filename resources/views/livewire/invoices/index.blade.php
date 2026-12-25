<div class="mx-auto flex max-w-6xl flex-col gap-5">
    <p class="text-ink-muted">
        {{ $viewAll ? 'فواتير المخبز كلها.' : 'الفواتير التي أصدرتها.' }}
        ابحث برقم الفاتورة أو برقم الحوالة.
    </p>

    <section class="grid grid-cols-2 gap-3 rounded-lg border border-line bg-surface p-4 md:grid-cols-[minmax(0,1fr)_auto_auto_auto] md:items-end" aria-label="بحث وتصفية">
        <div class="relative col-span-2 md:col-span-1">
            <label for="search" class="mb-2 block text-sm font-medium">بحث</label>
            <input
                id="search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="رقم الفاتورة أو رقم الحوالة"
                autocomplete="off"
                dir="auto"
                class="w-full rounded-md border border-line bg-surface px-3 py-2.5 transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none"
            >
        </div>

        <div class="flex flex-col gap-2">
            <label for="day" class="text-sm font-medium">اليوم</label>
            <input
                id="day"
                type="date"
                wire:model.live="day"
                @disabled(trim($search) !== '')
                class="rounded-md border border-line bg-surface px-3 py-2 transition-[border-color,box-shadow] duration-150 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none disabled:opacity-50"
            >
        </div>

        <x-form.select name="status" label="الحالة" wire:model.live="status">
            <option value="">الكل</option>
            @foreach ($statuses as $option)
                <option value="{{ $option->value }}">{{ $option->label() }}</option>
            @endforeach
        </x-form.select>

        @if ($viewAll)
            <x-form.select name="cashier" label="الكاشير" wire:model.live="cashier">
                <option value="">الكل</option>
                @foreach ($cashiers as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-form.select>
        @else
            <x-form.select name="type" label="النوع" wire:model.live="type">
                <option value="">الكل</option>
                @foreach ($types as $option)
                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                @endforeach
            </x-form.select>
        @endif
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted" aria-live="polite">
            <span class="font-medium text-ink">{{ (int) $totals->count > 0 ? \App\Support\Arabic::count((int) $totals->count, 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') : 'لا فواتير' }}</span>،
            مجموعها <x-money :amount="$totals->total" class="font-medium text-ink" />
            <span class="text-sm">(دون الملغاة)</span>
        </p>

        @if (ctype_digit($shift))
            <span class="inline-flex items-center gap-2 rounded-full bg-wheat-soft px-3 py-1 text-sm">
                وردية #{{ $shift }}
                <button type="button" wire:click="clearShift" class="rounded-full px-1 text-ink-muted hover:text-ink" aria-label="إلغاء تصفية الوردية">×</button>
            </span>
        @endif
    </div>

    <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="search, day, status, type, cashier, clearShift, nextPage, previousPage, gotoPage">
        @if ($invoices->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
                <p class="text-lg font-bold">{{ $filtering ? 'لا نتائج' : 'لا توجد فواتير بعد' }}</p>
                <p class="mt-1 text-ink-muted">
                    {{ $filtering ? 'جرّب رقماً أو تاريخاً آخر.' : 'تظهر هنا الفواتير بعد أول بيع.' }}
                </p>
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الفاتورة</th>
                        <th scope="col">التاريخ</th>
                        @if ($viewAll)
                            <th scope="col">الكاشير</th>
                        @endif
                        <th scope="col">الدفع</th>
                        <th scope="col">الإجمالي</th>
                        <th scope="col">الحالة</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoices as $invoice)
                        <tr wire:key="invoice-{{ $invoice->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => $invoice->isCancelled()])>
                            <td class="cell-title">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="tabular-nums">{{ $invoice->number }}</span>
                                    {{-- Direct sales are the usual case; only the others are named. --}}
                                    @if ($invoice->type !== \App\Enums\InvoiceType::Direct)
                                        <x-badge>{{ $invoice->type->label() }}</x-badge>
                                    @endif
                                    @if ($invoice->paper_reference !== null)
                                        <x-badge tone="warning">من الدفتر</x-badge>
                                    @endif
                                    @if ($invoice->customer)
                                        <span class="text-sm font-normal text-ink-muted">{{ $invoice->customer->name }}</span>
                                    @endif
                                </div>
                            </td>
                            <td data-label="التاريخ" class="tabular-nums">{{ $invoice->issued_at->translatedFormat('j F، H:i') }}</td>
                            @if ($viewAll)
                                <td data-label="الكاشير">{{ $invoice->issuedBy->name }}</td>
                            @endif
                            <td data-label="الدفع">
                                @forelse ($invoice->payments as $payment)
                                    <span class="block">
                                        {{ $payment->methodLabel() }}
                                        @if ($payment->reference)
                                            <span dir="ltr" class="text-sm text-ink-muted">{{ $payment->reference }}</span>
                                        @endif
                                    </span>
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td data-label="الإجمالي" class="font-medium"><x-money :amount="$invoice->total" /></td>
                            <td data-label="الحالة"><x-badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-badge></td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button-link :href="route('invoices.show', $invoice)" variant="secondary" size="sm">التفاصيل</x-button-link>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>

    <x-pagination :paginator="$invoices" />
</div>
