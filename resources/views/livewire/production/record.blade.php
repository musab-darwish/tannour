@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-3xl flex-col gap-5">
    <form wire:submit="save" class="flex flex-col gap-5" novalidate>
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="batch-title">
            <h2 id="batch-title" class="text-lg font-bold">الدفعة</h2>

            @if ($products->count() > 1)
                <x-form.select name="productId" label="المنتج" wire:model="productId">
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}">{{ $product->name }}</option>
                    @endforeach
                </x-form.select>
            @endif

            {{-- Only while an initiative has flour left: most days there is nothing to choose. --}}
            @if ($initiatives->isNotEmpty() || $initiativeId !== '')
                <x-form.select name="initiativeId" label="مصدر الطحين" wire:model="initiativeId">
                    <option value="">طحين المخبز</option>
                    @foreach ($initiatives as $initiative)
                        <option value="{{ $initiative->id }}">{{ $initiative->name }} (بقي {{ $trim($initiativeFlour[$initiative->id]) }} كغ)</option>
                    @endforeach
                </x-form.select>
            @endif

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <x-form.input name="flourKg" label="الطحين (كغ)" inputmode="decimal" autocomplete="off" blur ltr />
                <x-form.input name="breadKg" label="الخبز الجيد (كغ)" inputmode="decimal" autocomplete="off" blur ltr />
                <x-form.input name="wasteKg" label="التالف في الفرن (كغ)" inputmode="decimal" autocomplete="off" placeholder="0" hint="محروق أو مشوّه." blur ltr />
            </div>

            {{-- What the flour should give, and what is missing beyond the spoiled. --}}
            <dl class="grid grid-cols-2 gap-3 rounded-md bg-dough px-3 py-3" aria-live="polite">
                <div>
                    <dt class="text-sm text-ink-muted">المتوقع (× {{ $trim($ratio) }})</dt>
                    <dd class="text-lg font-bold">
                        @if ($expected !== null)
                            <span dir="ltr" class="tabular-nums">{{ $trim($expected) }}</span> كغ
                        @else
                            <span class="font-normal text-ink-muted">—</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">هدر غير مفسَّر</dt>
                    <dd @class(['text-lg font-bold', 'text-danger-ink' => $loss !== null && bccomp($loss, '0', 3) > 0, 'text-success-ink' => $loss !== null && bccomp($loss, '0', 3) <= 0])>
                        @if ($loss !== null)
                            <span dir="ltr" class="tabular-nums">{{ $trim($loss) }}</span> كغ
                        @else
                            <span class="font-normal text-ink-muted">—</span>
                        @endif
                    </dd>
                </div>
            </dl>
        </section>

        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="materials-title">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="materials-title" class="text-lg font-bold">المواد الأخرى</h2>
                <x-button variant="ghost" size="sm" wire:click="likeLastBatch" wire:loading.attr="disabled" wire:target="likeLastBatch">مثل الدفعة السابقة</x-button>
            </div>

            @error('materials')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror

            <ul class="flex flex-col gap-3">
                @foreach ($materials as $i => $line)
                    @php
                        $material = ctype_digit((string) ($line['material_id'] ?? '')) ? $materialOptions->get((int) $line['material_id']) : null;
                    @endphp
                    <li wire:key="material-{{ $i }}" class="grid grid-cols-[minmax(0,1fr)_7rem_auto] items-end gap-2">
                        <x-form.select :name="'materials.'.$i.'.material_id'" :label="$i === 0 ? 'المادة' : ''" wire:model.live="materials.{{ $i }}.material_id" :aria-label="'المادة '.($i + 1)">
                            <option value="">اختر...</option>
                            @foreach ($materialOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </x-form.select>
                        <x-form.input
                            :name="'materials.'.$i.'.quantity'"
                            :label="$i === 0 ? 'الكمية' : ''"
                            :aria-label="'الكمية '.($i + 1).($material ? ' ('.$material->unit->symbol().')' : '')"
                            :placeholder="$material?->unit->symbol()"
                            inputmode="decimal"
                            autocomplete="off"
                            compact
                            ltr
                        />
                        <x-button variant="ghost" size="sm" wire:click="removeMaterial({{ $i }})" :aria-label="'حذف المادة '.($i + 1)" class="mb-1 text-danger-ink">حذف</x-button>
                    </li>
                @endforeach
            </ul>

            <x-button variant="secondary" wire:click="addMaterial" class="sm:w-fit">إضافة مادة</x-button>
        </section>

        <x-form.actions>
            @if ($confirmingLoss && $loss !== null)
                {{-- Inside the bar, so on a phone the question is where the thumb just pressed. --}}
                <div role="alertdialog" aria-labelledby="unusual-loss" class="flex w-full animate-fade-in flex-col gap-3 rounded-md bg-warning-soft p-3 text-warning-ink md:max-w-xl">
                    <p id="unusual-loss" class="font-medium">
                        @if (bccomp($loss, '0', 3) > 0)
                            الهدر غير المفسَّر <span dir="ltr" class="font-bold tabular-nums">{{ $trim($loss) }}</span> كغ،
                            أي <span dir="ltr" class="font-bold tabular-nums">{{ $lossPercent }}%</span> من المتوقع
                        @else
                            الخبز أكثر من المتوقع بـ <span dir="ltr" class="font-bold tabular-nums">{{ $trim(ltrim($loss, '-')) }}</span> كغ،
                            أي <span dir="ltr" class="font-bold tabular-nums">{{ $lossPercent }}%</span> من المتوقع
                        @endif
                        (الحد <span dir="ltr" class="tabular-nums">{{ $lossLimit }}%</span>). راجع وزن الطحين والخبز. هل هي صحيحة؟
                    </p>
                    <div class="flex gap-2 *:flex-1">
                        <x-button wire:click="confirmLoss" wire:loading.attr="disabled" wire:target="confirmLoss">نعم، سجّل</x-button>
                        <x-button variant="secondary" wire:click="cancelLoss">تعديل الأوزان</x-button>
                    </div>
                </div>
            @else
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">تسجيل الدفعة</x-button>
            @endif
        </x-form.actions>
    </form>

    @if ($mine->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="mine-title">
            <h2 id="mine-title" class="text-lg font-bold">دفعاتك اليوم والمنتظرة</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($mine as $batch)
                    <li wire:key="batch-{{ $batch->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                        <p class="flex flex-wrap items-baseline gap-x-2">
                            <span class="font-bold tabular-nums">#{{ $batch->id }}</span>
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($batch->flour_kg) }}</span> كغ طحين ← <span dir="ltr" class="tabular-nums">{{ $trim($batch->bread_kg) }}</span> كغ خبز</span>
                            @if ($batch->initiative)
                                <span class="text-sm text-ink-muted">{{ $batch->initiative->name }}</span>
                            @endif
                            <span class="text-sm text-ink-muted tabular-nums">{{ $batch->produced_at->gte($dayStart) ? $batch->produced_at->format('H:i') : $batch->produced_at->translatedFormat('j F، H:i') }}</span>
                        </p>
                        <span class="flex items-center gap-2">
                            <x-badge :tone="$batch->status->tone()">{{ $batch->status->label() }}</x-badge>
                            @if ($batch->quality)
                                <x-badge :tone="$batch->quality->tone()">{{ $batch->quality->label() }}</x-badge>
                            @endif
                            @if ($batch->status === \App\Enums\ProductionBatchStatus::Pending && $cancellingId !== $batch->id)
                                <x-button variant="ghost" size="sm" aria-label="إلغاء الدفعة #{{ $batch->id }}" wire:click="startCancelling({{ $batch->id }})">إلغاء</x-button>
                            @endif
                        </span>
                        @if ($batch->decision_note || $batch->quality_note)
                            <p class="basis-full text-sm text-ink-muted">{{ $batch->decision_note ?? $batch->quality_note }}</p>
                        @endif
                        @if ($cancellingId === $batch->id)
                            <form wire:submit="cancel" class="flex basis-full animate-fade-in flex-col gap-3 pt-1" novalidate>
                                <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: كتبت وزن الطحين خطأ" autofocus />
                                <div class="flex gap-2 *:flex-1">
                                    <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancel">إلغاء الدفعة</x-button>
                                    <x-button variant="secondary" wire:click="stopCancelling">تراجع</x-button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
