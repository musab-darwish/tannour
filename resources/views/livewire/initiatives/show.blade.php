@php
    $trim = fn (string $value): string => \App\Support\Numbers::trimDecimal($value);
    $unit = $materials->firstWhere('id', (int) $material)?->unit->symbol();
@endphp

<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-2xl font-bold">{{ $initiative->name }}</h2>
                <p class="text-ink-muted">{{ $initiative->sponsor->name }} · {{ $initiative->distribution->label() }}</p>
            </div>
            <x-initiative-status :initiative="$initiative" />
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-ink-muted">رصيد الطحين</dt>
                <dd class="text-2xl font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($flour) }}</span> كغ</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">رصيد الخبز</dt>
                <dd class="text-2xl font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($bread) }}</span> كغ</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">المال المستلم</dt>
                <dd class="text-2xl font-bold"><x-money :amount="$money" /></dd>
            </div>
        </dl>

        <x-button-link :href="route('initiatives.bread', $initiative)" class="sm:w-fit">{{ $initiative->distribution->isGiven() ? 'توزيع الخبز' : 'خبز تلف أو بات' }}</x-button-link>
    </section>

    <form wire:submit="receive" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">تسجيل ما وصل</h2>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.select name="material" label="ما الذي وصل؟" wire:model.live="material">
                <option value="">اختر...</option>
                @foreach ($materials as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
                <option value="{{ \App\Livewire\Initiatives\Show::MONEY }}">مبلغ مالي</option>
            </x-form.select>
            <x-form.input
                name="quantity"
                :label="$material === \App\Livewire\Initiatives\Show::MONEY ? 'المبلغ ('.\App\Support\Money::symbol().')' : 'الكمية'.($unit ? ' ('.$unit.')' : '')"
                inputmode="decimal"
                autocomplete="off"
                compact
                ltr
            />
        </div>
        <x-form.input name="notes" label="ملاحظة (اختياري)" autocomplete="off" compact />

        @error('request')
            <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror

        <p class="text-sm text-ink-muted">المواد تدخل المخزن. المبلغ المالي يُسجَّل للمبادرة فقط، ولا يدخل درج الوردية.</p>

        <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="receive">تسجيل</x-button>
    </form>

    @if ($receipts->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="receipts-title">
            <h2 id="receipts-title" class="text-lg font-bold">ما استُلم</h2>

            <x-table>
                <thead>
                    <tr>
                        <th scope="col">ما وصل</th>
                        <th scope="col">التاريخ</th>
                        <th scope="col">استلمه</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($receipts as $receipt)
                        <tr wire:key="receipt-{{ $receipt->id }}" class="transition-colors md:hover:bg-dough/60">
                            @if ($cancellingId === $receipt->id && ! $receipt->isCancelled())
                                <td colspan="4">
                                    <form wire:submit="cancel" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                        <x-form.input name="cancelReason" :label="'سبب إلغاء استلام '.$receipt->label()" autocomplete="off" placeholder="مثلاً: سُجّل مرتين" autofocus compact />
                                        <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                            <x-button type="submit" variant="danger" size="sm" wire:loading.attr="disabled" wire:target="cancel">تأكيد الإلغاء</x-button>
                                            <x-button variant="secondary" size="sm" wire:click="stopCancelling">تراجع</x-button>
                                        </div>
                                    </form>
                                </td>
                            @else
                                <td class="cell-title">
                                    <div class="flex flex-col gap-0.5">
                                        <span @class(['text-ink-muted line-through' => $receipt->isCancelled()])>{{ $receipt->label() }}</span>
                                        @if ($receipt->notes)
                                            <span class="text-sm font-normal text-ink-muted">{{ $receipt->notes }}</span>
                                        @endif
                                        @if ($receipt->isCancelled())
                                            <span class="text-sm font-normal text-danger-ink">ملغى: {{ $receipt->cancelled_reason }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="التاريخ" class="tabular-nums">{{ $receipt->created_at->translatedFormat('j F Y، H:i') }}</td>
                                <td data-label="استلمه">{{ $receipt->receivedBy->name }}</td>
                                <td @class(['cell-actions', 'max-md:hidden' => $receipt->isCancelled()])>
                                    @unless ($receipt->isCancelled())
                                        <x-button variant="outline-danger" size="sm" wire:click="startCancelling({{ $receipt->id }})">إلغاء</x-button>
                                    @endunless
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <x-pagination :paginator="$receipts" />
        </section>
    @endif

    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div>
            <h2 class="text-lg font-bold">تقرير للجهة الداعمة</h2>
            <p class="text-sm text-ink-muted">اتركهما فارغين لتقرير المبادرة كلها.</p>
        </div>
        <div class="grid grid-cols-2 gap-3 sm:max-w-md">
            <x-form.input name="reportFrom" label="من" type="date" live compact ltr />
            <x-form.input name="reportTo" label="إلى" type="date" live compact ltr />
        </div>
        {{-- A new tab, not a navigation: the printed page prints itself. --}}
        <a href="{{ route('initiatives.report', ['initiative' => $initiative, ...array_filter(['from' => $reportFrom, 'to' => $reportTo])]) }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98] sm:w-fit">طباعة التقرير</a>
    </section>

    <div class="flex gap-2 max-sm:*:flex-1">
        <x-button-link :href="route('initiatives.index')" variant="secondary">رجوع</x-button-link>
        <x-button-link :href="route('initiatives.edit', $initiative)" variant="secondary">تعديل المبادرة</x-button-link>
    </div>
</div>
