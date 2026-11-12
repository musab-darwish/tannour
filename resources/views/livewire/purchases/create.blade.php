@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-3xl flex-col gap-5">
    @if ($preview)
        {{-- Step two: exactly what will be recorded, before it is final. --}}
        <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="review-title">
            <div>
                <h2 id="review-title" class="text-lg font-bold">مراجعة فاتورة الشراء</h2>
                <p class="mt-1 text-ink-muted">
                    من {{ $suppliers->firstWhere('id', (int) $supplierId)?->name }}،
                    بتاريخ <span class="tabular-nums">{{ $preview['date']->translatedFormat('j F Y') }}</span>
                    @if ($preview['reference'])
                        — ورقة المورد رقم <span dir="ltr" class="font-medium">{{ $preview['reference'] }}</span>
                    @endif
                </p>
            </div>

            @if ($samePaper)
                <p role="alert" class="rounded-md bg-warning-soft px-3 py-2.5 leading-relaxed text-warning-ink">
                    <span class="font-bold">انتبه:</span>
                    سُجّلت من قبل فاتورة من هذا المورد بنفس رقم الورقة:
                    <a href="{{ route('purchases.show', $samePaper) }}" wire:navigate class="font-medium underline underline-offset-4">مشتريات {{ $samePaper->number }}</a>
                    بتاريخ <span class="tabular-nums">{{ $samePaper->purchased_on->translatedFormat('j F Y') }}</span> وبمبلغ <x-money :amount="$samePaper->total" />.
                    تأكد أنها ليست الورقة نفسها قبل التسجيل.
                </p>
            @endif

            <ul class="flex flex-col divide-y divide-line rounded-md border border-line px-3">
                @foreach ($preview['lines'] as $line)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
                        <span class="font-medium">{{ $line['material']->name }}</span>
                        <span class="flex flex-wrap items-baseline gap-x-3">
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($line['quantity']) }}</span> {{ $line['material']->unit->symbol() }}</span>
                            <span class="text-sm text-ink-muted">
                                <span dir="ltr" class="tabular-nums">{{ $trim($line['unit_price']) }}</span> {{ \App\Support\Money::symbol() }} {{ $line['material']->unit->perLabel() }}
                            </span>
                            <x-money :amount="$line['total']" class="font-bold" />
                        </span>
                    </li>
                @endforeach
            </ul>

            <p class="flex items-baseline justify-between text-lg">
                <span class="font-medium">الإجمالي</span>
                <x-money :amount="$preview['total']" class="text-2xl font-bold" />
            </p>

            <p class="text-sm text-ink-muted">تدخل الكميات المخزن الآن، والفاتورة تبقى غير مدفوعة حتى تُسجَّل دفعاتها. الفاتورة لا تُعدَّل بعد تسجيلها، بل تُلغى بسبب.</p>

            <x-form.actions>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $samePaper ? 'تسجيل رغم ذلك' : 'تسجيل الفاتورة' }}</x-button>
                <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
            </x-form.actions>
        </section>
    @else
        <form wire:submit="review" class="flex flex-col gap-5" novalidate>
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="bill-title">
                <h2 id="bill-title" class="text-lg font-bold">الفاتورة</h2>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-1">
                        <x-form.select name="supplierId" label="المورد" wire:model="supplierId">
                            <option value="">اختر...</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                            @endforeach
                        </x-form.select>
                        @if ($suppliers->isEmpty())
                            <a href="{{ route('suppliers.index') }}" wire:navigate class="text-sm text-crust underline-offset-4 hover:underline">لا موردين بعد: أضف مورداً</a>
                        @endif
                    </div>

                    <x-form.input name="purchasedOn" label="تاريخ الشراء" type="date" :max="today()->toDateString()" />
                </div>

                <x-form.input name="supplierReference" label="رقم ورقة المورد (اختياري)" autocomplete="off" hint="الرقم المطبوع على فاتورة المورد، لكشف إدخال الورقة نفسها مرتين." ltr />
            </section>

            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="lines-title">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="lines-title" class="text-lg font-bold">البنود</h2>
                    <p class="text-ink-muted">المجموع <x-money :amount="$runningTotal" class="font-bold text-ink" /></p>
                </div>

                @error('lines')
                    <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                @enderror

                <ol class="flex flex-col gap-3">
                    @foreach ($lines as $i => $line)
                        @php
                            $material = ctype_digit((string) ($line['material_id'] ?? '')) ? $materials->get((int) $line['material_id']) : null;
                        @endphp
                        <li wire:key="line-{{ $i }}" class="flex animate-fade-in flex-col gap-3 rounded-md border border-line p-3">
                            <div class="flex items-end gap-2">
                                <div class="min-w-0 flex-1">
                                    <x-form.select :name="'lines.'.$i.'.material_id'" :label="'البند '.($i + 1)" wire:model.live="lines.{{ $i }}.material_id">
                                        <option value="">اختر المادة...</option>
                                        @foreach ($materials as $option)
                                            <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->unit->symbol() }})</option>
                                        @endforeach
                                    </x-form.select>
                                </div>
                                @if (count($lines) > 1)
                                    <x-button variant="ghost" size="sm" wire:click="removeLine({{ $i }})" :aria-label="'حذف البند '.($i + 1)" class="mb-1 text-danger-ink">حذف</x-button>
                                @endif
                            </div>

                            <div @class(['grid gap-3', 'grid-cols-2' => ! $material?->isFlour(), 'grid-cols-2 sm:grid-cols-3' => $material?->isFlour()])>
                                @if ($material?->isFlour())
                                    <x-form.input
                                        :name="'lines.'.$i.'.bags'"
                                        label="أكياس (اختياري)"
                                        inputmode="numeric"
                                        autocomplete="off"
                                        :hint="'× '.$trim($bagWeight).' كغ'"
                                        blur
                                        compact
                                        ltr
                                    />
                                @endif
                                <x-form.input :name="'lines.'.$i.'.quantity'" :label="'الكمية'.($material ? ' ('.$material->unit->symbol().')' : '')" inputmode="decimal" autocomplete="off" compact ltr />
                                <x-form.input :name="'lines.'.$i.'.total'" label="إجمالي البند" inputmode="decimal" autocomplete="off" blur compact ltr />
                            </div>
                        </li>
                    @endforeach
                </ol>

                @if (count($lines) < \App\Services\PurchaseService::MAX_LINES)
                    <x-button variant="secondary" wire:click="addLine" class="sm:w-fit">إضافة بند</x-button>
                @endif
            </section>

            <x-form.actions>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                <x-button-link :href="route('purchases.index')" variant="secondary">رجوع</x-button-link>
            </x-form.actions>
        </form>
    @endif
</div>
