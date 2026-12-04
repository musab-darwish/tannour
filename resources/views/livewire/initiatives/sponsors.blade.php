<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">من يدعم المخبز بطحين أو وقود أو مال.</p>
        <x-button-link :href="route('initiatives.index')" variant="secondary" class="max-sm:w-full">المبادرات</x-button-link>
    </div>

    <form wire:submit="save" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">{{ $editingId === null ? 'جهة جديدة' : 'تعديل جهة' }}</h2>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.input name="name" label="اسم الجهة" autocomplete="off" />
            <x-form.input name="contact" label="للتواصل (اختياري)" autocomplete="off" placeholder="اسم الشخص ورقمه" />
        </div>

        <div class="flex gap-2 max-sm:*:flex-1">
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $editingId === null ? 'إضافة' : 'حفظ' }}</x-button>
            @if ($editingId !== null)
                <x-button variant="secondary" wire:click="cancel">إلغاء</x-button>
            @endif
        </div>
    </form>

    @if ($sponsors->isNotEmpty())
        <x-table>
            <thead>
                <tr>
                    <th scope="col">الجهة</th>
                    <th scope="col">للتواصل</th>
                    <th scope="col">المبادرات</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sponsors as $sponsor)
                    <tr wire:key="sponsor-{{ $sponsor->id }}" class="transition-colors md:hover:bg-dough/60">
                        <td class="cell-title">{{ $sponsor->name }}</td>
                        <td data-label="للتواصل">{{ $sponsor->contact ?? '—' }}</td>
                        <td data-label="المبادرات">{{ $sponsor->initiatives_count }}</td>
                        <td class="cell-actions">
                            <x-button variant="secondary" size="sm" wire:click="edit({{ $sponsor->id }})" x-on:click="window.scrollTo({ top: 0 })">تعديل</x-button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
</div>
