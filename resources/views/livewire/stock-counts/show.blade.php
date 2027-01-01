@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    @if ($count->status === \App\Enums\StockCountStatus::Cancelled)
        <div role="note" class="rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">ملغى</p>
            <p class="mt-1">ألغاه {{ $count->decidedBy?->name }} في {{ $count->decided_at->translatedFormat('j F Y، H:i') }}. السبب: {{ $count->decision_note }}. لم يتغير شيء في المخزن.</p>
        </div>
    @elseif ($count->status === \App\Enums\StockCountStatus::Approved)
        <div role="note" class="rounded-md bg-success-soft px-4 py-3 text-success-ink">
            <p class="font-bold">معتمد</p>
            {{-- One line: a line break before "،" or "." would show as a space. --}}
            <p class="mt-1">اعتمده {{ $count->decidedBy?->name }} في {{ $count->decided_at->translatedFormat('j F Y، H:i') }}{{ $count->decided_by === $count->submitted_by ? ' (وهو من أرسله)' : '' }}{{ $adjusted->isEmpty() ? '. كل المواد طابقت المسجّل، فلم تلزم تسوية.' : '، وسُوّيت '.\App\Support\Arabic::count($adjusted->count(), 'مادة واحدة', 'مادتان', 'مواد', 'مادة').' في المخزن بحركة "تسوية جرد".' }}</p>
        </div>
    @elseif ($count->status === \App\Enums\StockCountStatus::Rejected)
        <div role="note" class="rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">مرفوض</p>
            <p class="mt-1">رفضه {{ $count->decidedBy?->name }} في {{ $count->decided_at->translatedFormat('j F Y، H:i') }}. السبب: {{ $count->decision_note }}. لم يتغير شيء في المخزن.</p>
        </div>
    @elseif ($count->status === \App\Enums\StockCountStatus::Submitted)
        <p role="note" class="rounded-md bg-warning-soft px-4 py-3 text-warning-ink">
            أرسله {{ $count->submittedBy?->name }} في {{ $count->submitted_at->translatedFormat('j F Y، H:i') }}، وينتظر اعتماد صاحب المخبز. كمياته لا تتغير بعد الآن.
        </p>
    @endif

    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-2xl font-bold tabular-nums">الجرد #{{ $count->id }}</h2>
            <x-badge :tone="$count->status->tone()">{{ $count->status->label() }}</x-badge>
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div>
                <dt class="text-sm text-ink-muted">بدأه</dt>
                <dd class="font-medium">{{ $count->startedBy->name }}، <span class="tabular-nums">{{ $count->created_at->translatedFormat('j F، H:i') }}</span></dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">عُدّ</dt>
                <dd class="font-medium tabular-nums">{{ $counted }} من {{ $count->items->count() }}</dd>
            </div>
            @if ($seesCosts)
                <div>
                    <dt class="text-sm text-ink-muted">قيمة النقص</dt>
                    <dd><x-money :amount="$shortValue" :class="bccomp($shortValue, '0', 2) < 0 ? 'font-bold text-danger-ink' : 'font-bold'" /></dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">قيمة الزيادة</dt>
                    <dd><x-money :amount="$overValue" class="font-bold" /></dd>
                </div>
            @endif
        </dl>

        <p class="text-sm text-ink-muted">
            "المسجّل" هو رصيد النظام لحظة إدخال الكمية، والفرق منه.
            @if ($seesCosts)
                القيمة بمتوسط تكلفة المادة من مشترياتها.
            @endif
        </p>
    </section>

    <x-table>
        <thead>
            <tr>
                <th scope="col">المادة</th>
                <th scope="col">الفعلي</th>
                <th scope="col">المسجّل عند العدّ</th>
                <th scope="col">الفرق</th>
                @if ($seesCosts)
                    <th scope="col">القيمة</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($count->items as $item)
                @php
                    $unit = $item->material->unit->symbol();
                    $difference = $item->difference();
                    $value = $valueOf($item);
                @endphp
                <tr wire:key="item-{{ $item->id }}" class="transition-colors md:hover:bg-dough/60">
                    <td class="cell-title">
                        <a href="{{ route('materials.show', $item->material) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $item->material->name }}</a>
                        <span class="text-sm font-normal text-ink-muted">({{ $unit }})</span>
                    </td>
                    <td data-label="الفعلي">
                        @if ($canCount)
                            <form wire:submit="record({{ $item->id }})" class="flex items-start gap-2" novalidate>
                                <div class="w-28 shrink-0">
                                    <label for="actual-{{ $item->id }}" class="sr-only">الكمية الفعلية من {{ $item->material->name }}</label>
                                    <input
                                        id="actual-{{ $item->id }}"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        dir="ltr"
                                        wire:model="actual.{{ $item->id }}"
                                        @error("actual.{$item->id}") aria-invalid="true" @enderror
                                        class="w-full rounded-md border border-line bg-surface px-3 py-2 text-end tabular-nums transition-[border-color,box-shadow] duration-150 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none aria-invalid:border-danger"
                                    >
                                </div>
                                <x-button type="submit" :variant="$item->isCounted() ? 'ghost' : 'secondary'" size="sm" wire:loading.attr="disabled" wire:target="record({{ $item->id }})">
                                    {{ $item->isCounted() ? 'تحديث' : 'حفظ' }}
                                </x-button>
                            </form>
                            @error("actual.{$item->id}")
                                <p class="mt-1 animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                            @enderror
                        @elseif ($item->isCounted())
                            <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($item->actual_qty) }}</span> {{ $unit }}</span>
                        @else
                            <span class="text-ink-muted">لم يُعدّ</span>
                        @endif
                    </td>
                    <td data-label="المسجّل عند العدّ">
                        @if ($item->isCounted())
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($item->system_qty) }}</span> {{ $unit }}</span>
                            <span class="block text-xs text-ink-muted tabular-nums">{{ $item->counted_at->format('H:i') }}</span>
                        @else
                            —
                        @endif
                    </td>
                    <td data-label="الفرق">
                        @if ($difference === null)
                            —
                        @elseif (bccomp($difference, '0', 3) === 0)
                            <x-badge tone="success">مطابق</x-badge>
                        @else
                            <span @class(['font-bold', 'text-danger-ink' => bccomp($difference, '0', 3) < 0, 'text-success-ink' => bccomp($difference, '0', 3) > 0])>
                                <span dir="ltr" class="tabular-nums">{{ bccomp($difference, '0', 3) > 0 ? '+' : '' }}{{ $trim($difference) }}</span> {{ $unit }}
                            </span>
                            @if ($item->isLarge())
                                <span class="block text-xs font-medium text-warning-ink">أكثر من نصف المسجّل: خطأ كتابة؟</span>
                            @endif
                        @endif
                    </td>
                    @if ($seesCosts)
                        <td data-label="القيمة">
                            @if ($value !== null && bccomp($value, '0', 2) !== 0)
                                <x-money :amount="$value" :class="bccomp($value, '0', 2) < 0 ? 'text-danger-ink' : ''" />
                            @else
                                <span class="text-ink-muted">—</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>

    {{-- The owner's decision: approve (the differences are adjusted) or reject with a reason. --}}
    @if ($canDecide)
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="decide-title">
            <h2 id="decide-title" class="text-lg font-bold">الاعتماد</h2>

            @if ($adjusted->isEmpty())
                <p>كل المواد طابقت المسجّل: الاعتماد لا يغيّر شيئاً في المخزن.</p>
            @else
                <div>
                    <p>عند الاعتماد تُسجَّل حركات "تسوية جرد":</p>
                    <ul class="mt-2 flex flex-col gap-1">
                        @foreach ($adjusted as $item)
                            @php
                                $difference = $item->difference();
                            @endphp
                            <li class="flex flex-wrap items-baseline justify-between gap-x-3">
                                <span>{{ $item->material->name }}</span>
                                <span @class(['font-bold', 'text-danger-ink' => bccomp($difference, '0', 3) < 0, 'text-success-ink' => bccomp($difference, '0', 3) > 0])>
                                    {{ bccomp($difference, '0', 3) < 0 ? 'يخرج' : 'يدخل' }}
                                    <span dir="ltr" class="tabular-nums">{{ $trim(ltrim($difference, '-')) }}</span> {{ $item->material->unit->symbol() }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($count->submitted_by === auth()->id())
                <p class="text-sm text-ink-muted">أنت من أرسل هذا الجرد؛ يظهر ذلك عند اعتماده.</p>
            @endif

            @if ($rejecting)
                <form wire:submit="reject" class="flex animate-fade-in flex-col gap-4" novalidate>
                    <x-form.input name="rejectReason" label="سبب الرفض" autocomplete="off" placeholder="مثلاً: فرق الطحين كبير، أعيدوا العدّ" autofocus />
                    <div class="flex gap-2 *:flex-1">
                        <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="reject">رفض الجرد</x-button>
                        <x-button variant="secondary" wire:click="$set('rejecting', false)">تراجع</x-button>
                    </div>
                </form>
            @else
                @if ($large->isNotEmpty())
                    <p role="note" class="rounded-md bg-warning-soft px-4 py-3 text-sm font-medium text-warning-ink">
                        الفرق أكبر من نصف المسجّل عند: {{ $large->implode('، ') }}. قد يكون خطأ كتابة (12.5 بدل 1250)، والتسوية لا يُتراجع عنها: إن لم تكن متأكداً فارفضه ليُعاد العدّ.
                    </p>
                @endif

                @php
                    // What the adjustments are worth, the parts that are not nothing; only for whoever sees costs.
                    $worth = $seesCosts ? collect([
                        bccomp($shortValue, '0', 2) !== 0 ? 'نقص بقيمة '.\App\Support\Money::display(ltrim($shortValue, '-')) : null,
                        bccomp($overValue, '0', 2) !== 0 ? 'زيادة بقيمة '.\App\Support\Money::display($overValue) : null,
                    ])->filter()->implode('، و') : '';
                    $valuesNote = $worth !== '' ? $worth.'. ' : '';
                @endphp

                {{-- A grid, not flex-1: the confirm's wrapper is display:contents, so its button is the grid item. --}}
                <div class="grid grid-cols-2 gap-2 sm:flex">
                    <x-confirm
                        title="اعتماد الجرد؟"
                        :message="$adjusted->isEmpty() ? 'لا فروقات: لن يتغير شيء في المخزن.' : $valuesNote.($large->isNotEmpty() ? 'الفرق أكبر من نصف المسجّل عند: '.$large->implode('، ').'. ' : '').'تُسجَّل حركات التسوية في المخزن، ولا يُتراجع عنها؛ الخطأ يُصحَّح بجرد جديد.'"
                        confirm-label="اعتماد"
                        tone="neutral"
                        wire:click="approve"
                    >
                        <x-slot:trigger>
                            <x-button variant="outline-success">اعتماد</x-button>
                        </x-slot:trigger>
                    </x-confirm>
                    <x-button variant="outline-danger" wire:click="$set('rejecting', true)">رفض</x-button>
                </div>
            @endif
        </section>
    @endif

    @if ($canCount && $cancelling)
        <form wire:submit="cancelCount" class="flex animate-fade-in flex-col gap-4 rounded-lg border border-danger/40 bg-surface p-4 sm:p-5" novalidate>
            <h2 class="text-lg font-bold text-danger-ink">إلغاء الجرد #{{ $count->id }}</h2>
            <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: بدأنا قبل وصول البضاعة" />
            <div class="flex gap-2 *:flex-1">
                <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancelCount">إلغاء الجرد</x-button>
                <x-button variant="secondary" wire:click="$set('cancelling', false)">تراجع</x-button>
            </div>
        </form>
    @endif

    <div class="flex flex-wrap gap-2 max-sm:*:w-full">
        <x-button-link :href="route('stock-counts.index')" variant="secondary">رجوع إلى الجرد</x-button-link>

        @if ($canCount && ! $cancelling)
            <x-button variant="outline-danger" wire:click="$set('cancelling', true)" class="sm:ms-auto">إلغاء الجرد</x-button>
            <x-confirm
                title="إرسال الجرد للاعتماد؟"
                message="لا تتغير كمياته بعد الإرسال. صاحب المخبز يعتمده فتُسوّى الفروقات، أو يرفضه."
                confirm-label="إرسال"
                tone="neutral"
                wire:click="submit"
            >
                <x-slot:trigger>
                    <x-button :disabled="$counted < $count->items->count()">إرسال للاعتماد</x-button>
                </x-slot:trigger>
            </x-confirm>
        @endif
    </div>
</div>
