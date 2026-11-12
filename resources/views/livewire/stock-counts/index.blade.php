<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <p class="text-ink-muted">عُدّ ما في المخزن فعلاً، فيقارنه النظام بما تقوله الحركات. صاحب المخبز يعتمد الفروقات فتُسوّى.</p>

    @if ($openCount)
        <a
            href="{{ route('stock-counts.show', $openCount) }}"
            wire:navigate
            class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-warning-soft px-4 py-3 text-warning-ink transition-colors hover:bg-warning-soft/70"
        >
            <span><span class="font-bold">الجرد #{{ $openCount->id }}</span> {{ $openCount->status->label() }}. لا يبدأ جرد آخر حتى ينتهي.</span>
            <span class="font-medium">فتحه</span>
        </a>
    @elseif ($canCount)
        <form wire:submit="start" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-lg font-bold">جرد جديد</h2>
                <div class="flex gap-3 text-sm">
                    <button type="button" wire:click="selectAll" class="text-crust underline-offset-4 hover:underline">الكل</button>
                    <button type="button" wire:click="selectNone" class="text-crust underline-offset-4 hover:underline">لا شيء</button>
                </div>
            </div>

            <fieldset>
                <legend class="sr-only">المواد التي تُعدّ</legend>
                <div class="grid gap-2 sm:grid-cols-2 md:grid-cols-3">
                    @foreach ($materials as $material)
                        <label wire:key="pick-{{ $material->id }}" class="relative flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-2.5 transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                            <input type="checkbox" wire:model="materialIds" value="{{ $material->id }}" class="size-4 accent-crust">
                            <span>{{ $material->name }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            @error('materialIds')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror

            <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="start">بدء الجرد</x-button>
        </form>
    @endif

    @if ($counts->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            لا جرد بعد. أول جرد يُدخل أرصدة المخزن الافتتاحية.
        </div>
    @else
        <x-table>
            <thead>
                <tr>
                    <th scope="col">الجرد</th>
                    <th scope="col">بدأه</th>
                    <th scope="col">المواد</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($counts as $count)
                    <tr wire:key="count-{{ $count->id }}" class="transition-colors md:hover:bg-dough/60">
                        <td class="cell-title tabular-nums">الجرد #{{ $count->id }}</td>
                        <td data-label="بدأه">{{ $count->startedBy->name }}، <span class="tabular-nums">{{ $count->created_at->translatedFormat('j F Y') }}</span></td>
                        <td data-label="المواد" class="tabular-nums">{{ $count->counted_count }} من {{ $count->items_count }}</td>
                        <td data-label="الحالة"><x-badge :tone="$count->status->tone()">{{ $count->status->label() }}</x-badge></td>
                        <td class="cell-actions">
                            <div class="flex gap-2 md:justify-end">
                                <x-button-link :href="route('stock-counts.show', $count)" variant="secondary" size="sm">{{ $count->isDraft() && $canCount ? 'متابعة العدّ' : 'التفاصيل' }}</x-button-link>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>

        <x-pagination :paginator="$counts" />
    @endif
</div>
