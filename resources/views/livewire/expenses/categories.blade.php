<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما تُصنَّف تحته المصاريف. تصنيف الرواتب يسجّله المسير وحده.</p>
        <x-button-link :href="route('expenses.index')" variant="secondary" class="max-sm:w-full">المصاريف</x-button-link>
    </div>

    <form wire:submit="save" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">{{ $editingId === null ? 'تصنيف جديد' : 'تعديل تصنيف' }}</h2>

        <x-form.input name="name" label="اسم التصنيف" autocomplete="off" placeholder="مثلاً: نظافة، مواصلات" />

        <div class="flex gap-2 max-sm:*:flex-1">
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $editingId === null ? 'إضافة' : 'حفظ' }}</x-button>
            @if ($editingId !== null)
                <x-button variant="secondary" wire:click="cancel">إلغاء</x-button>
            @endif
        </div>
    </form>

    <x-table>
        <thead>
            <tr>
                <th scope="col">التصنيف</th>
                <th scope="col">المصاريف</th>
                <th scope="col">الحالة</th>
                <th scope="col"><span class="sr-only">إجراءات</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($categories as $category)
                <tr wire:key="category-{{ $category->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => ! $category->is_active])>
                    <td class="cell-title">{{ $category->name }}</td>
                    <td data-label="المصاريف">{{ $category->expenses_count }}</td>
                    <td data-label="الحالة">
                        @if ($category->is_payroll)
                            <x-badge tone="neutral">من المسير</x-badge>
                        @elseif ($category->is_active)
                            <x-badge tone="success">مستخدم</x-badge>
                        @else
                            <x-badge tone="neutral">متوقف</x-badge>
                        @endif
                    </td>
                    <td class="cell-actions">
                        @unless ($category->is_payroll)
                            <div class="flex gap-2 md:justify-end">
                                <x-button variant="secondary" size="sm" wire:click="edit({{ $category->id }})" x-on:click="window.scrollTo({ top: 0 })">تعديل</x-button>

                                @if ($category->is_active)
                                    <x-confirm
                                        :title="'إيقاف تصنيف '.$category->name.'؟'"
                                        message="لن يظهر في نموذج المصروف، وتبقى مصاريفه كما هي. يمكن إعادته لاحقاً."
                                        confirm-label="إيقاف"
                                        wire:click="setActive({{ $category->id }}, false)"
                                    >
                                        <x-slot:trigger>
                                            <x-button variant="outline-danger" size="sm">إيقاف</x-button>
                                        </x-slot:trigger>
                                    </x-confirm>
                                @else
                                    <x-button variant="outline-success" size="sm" wire:click="setActive({{ $category->id }}, true)">إعادة</x-button>
                                @endif
                            </div>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
</div>
