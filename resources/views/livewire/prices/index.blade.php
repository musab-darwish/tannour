<div class="mx-auto flex max-w-5xl flex-col gap-6">
    <p class="text-ink-muted">
        السعر المحفوظ لا يُعدَّل ولا يُحذف. لتغييره أضف سعراً جديداً، والفواتير القديمة تبقى بسعرها وقت البيع.
    </p>

    <div class="grid items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
        @foreach ($cards as $card)
            <section wire:key="price-{{ $card['type']->value }}-{{ $card['product']?->id }}" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
                <div>
                    <h2 class="text-lg font-bold">{{ $card['type']->titleFor($card['product']) }}</h2>
                    <p class="mt-1 text-sm text-ink-muted">{{ $card['type']->description() }}</p>
                </div>

                @if ($card['current'])
                    <div>
                        <p class="text-3xl font-bold">
                            <x-money :amount="$card['current']->value" />
                            <span class="text-base font-medium text-ink-muted">{{ $card['product']?->unit->perLabel() ?? $card['type']->unit() }}</span>
                        </p>
                        <p class="mt-1 text-sm text-ink-muted">
                            ساري منذ {{ $card['current']->effective_from->translatedFormat('j F Y') }}
                        </p>
                    </div>
                @else
                    <div class="flex">
                        <x-badge tone="warning">لم يُحدَّد بعد</x-badge>
                    </div>
                @endif

                @if ($card['next'])
                    <p class="rounded-md bg-wheat-soft px-3 py-2 text-sm">
                        يبدأ {{ $card['next']->effective_from->translatedFormat('j F Y') }}:
                        <x-money :amount="$card['next']->value" class="font-bold" />
                    </p>
                @endif

                @if (! $this->isEditing($card['type'], $card['product']))
                    <x-button variant="secondary" wire:click="startEditing('{{ $card['type']->value }}', {{ $card['product']?->id ?? 'null' }})">
                        {{ $card['current'] ? 'تغيير السعر' : 'تحديد السعر' }}
                    </x-button>
                @elseif ($summary)
                    {{-- Step two: say exactly what will change, before it becomes permanent. --}}
                    <div class="flex animate-fade-in flex-col gap-3 border-t border-line pt-4">
                        <p class="leading-relaxed">
                            سيصبح {{ $summary['title'] }}
                            <x-money :amount="$summary['new']" class="font-bold" />
                            @if ($summary['current'])
                                بدل <x-money :amount="$summary['current']" />
                            @endif
                            {{ $summary['starts'] }}.
                        </p>

                        @if ($summary['isLargeChange'])
                            <p role="alert" class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
                                الفرق عن السعر الحالي كبير. تأكد من الرقم، فالسعر لا يُعدَّل بعد حفظه.
                            </p>
                        @endif

                        <div class="flex gap-2 *:flex-1">
                            <x-button wire:click="save">تأكيد السعر</x-button>
                            <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
                        </div>
                    </div>
                @else
                    {{-- Step one: the form. --}}
                    <form wire:submit="review" class="flex animate-fade-in flex-col gap-4 border-t border-line pt-4" novalidate>
                        <x-form.input
                            name="value"
                            label="السعر الجديد (شيكل)"
                            inputmode="decimal"
                            autocomplete="off"
                            placeholder="0.00"
                            autofocus
                            ltr
                        />

                        <fieldset class="flex flex-col gap-2">
                            <legend class="mb-2 font-medium">يبدأ العمل به</legend>

                            <div class="grid grid-cols-2 gap-2">
                                @foreach (['now' => 'من الآن', 'date' => 'من تاريخ'] as $mode => $modeLabel)
                                    <label class="flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-2.5 transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                                        <input type="radio" wire:model.live="startMode" value="{{ $mode }}" class="size-4 accent-crust">
                                        <span class="font-medium">{{ $modeLabel }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>

                        @if ($startMode === 'date')
                            <x-form.input name="startDate" label="التاريخ" type="date" :min="now()->addDay()->toDateString()" />
                        @endif

                        @error('effective_from')
                            <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                        @enderror

                        <x-form.input name="note" label="السبب (اختياري)" autocomplete="off" placeholder="مثلاً: ارتفاع سعر الطحين" />

                        <div class="flex gap-2 *:flex-1">
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                            <x-button variant="secondary" wire:click="closeForm">إلغاء</x-button>
                        </div>
                    </form>
                @endif
            </section>
        @endforeach
    </div>

    <section class="flex flex-col gap-3">
        <h2 class="text-lg font-bold">سجل الأسعار</h2>

        @if ($history->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
                لم يُحدَّد أي سعر بعد.
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">السعر</th>
                        <th scope="col">القيمة</th>
                        <th scope="col">يبدأ من</th>
                        <th scope="col">الحالة</th>
                        <th scope="col">أدخله</th>
                        <th scope="col">السبب</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $price)
                        <tr wire:key="history-{{ $price->id }}" class="transition-colors md:hover:bg-dough/60">
                            <td class="cell-title">{{ $price->title() }}</td>
                            <td data-label="القيمة"><x-money :amount="$price->value" /></td>
                            <td data-label="يبدأ من" class="tabular-nums">{{ $price->effective_from->translatedFormat('j F Y، H:i') }}</td>
                            <td data-label="الحالة">
                                @if ($price->isUpcoming())
                                    <x-badge tone="warning">قادم</x-badge>
                                @elseif (in_array($price->id, $currentIds, true))
                                    <x-badge tone="success">ساري</x-badge>
                                @else
                                    <x-badge>سابق</x-badge>
                                @endif
                            </td>
                            <td data-label="أدخله">{{ $price->createdBy->name }}</td>
                            <td data-label="السبب">{{ $price->note ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <x-pagination :paginator="$history" />
        @endif
    </section>
</div>
