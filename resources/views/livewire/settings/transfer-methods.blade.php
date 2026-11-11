<div class="mx-auto flex max-w-2xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">البنوك والتطبيقات التي يقبل المخبز التحويل عليها.</p>

        <x-button-link :href="route('settings.index')" variant="secondary" size="sm">رجوع للإعدادات</x-button-link>
    </div>

    <form wire:submit="add" class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:flex-row sm:items-start sm:p-5" novalidate>
        <div class="min-w-0 flex-1">
            <x-form.input name="newName" label="طريقة جديدة" autocomplete="off" placeholder="مثلاً: بنك القدس" class="w-full" />
        </div>

        <x-button type="submit" class="sm:mt-8" wire:loading.attr="disabled" wire:target="add">إضافة</x-button>
    </form>

    @if ($methods->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            لا توجد طرق تحويل بعد. أضف أول طريقة ليستطيع الكاشير قبول التحويلات.
        </div>
    @else
        <x-table>
            <thead>
                <tr>
                    <th scope="col">الطريقة</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($methods as $method)
                    <tr wire:key="method-{{ $method->id }}" wire:transition class="transition-colors md:hover:bg-dough/60">
                        @if ($editingId === $method->id)
                            <td colspan="3">
                                <form wire:submit="saveName" class="flex w-full animate-fade-in flex-col gap-3 sm:flex-row sm:items-start" novalidate>
                                    <div class="min-w-0 flex-1">
                                        <x-form.input name="editingName" label="الاسم" autocomplete="off" autofocus compact class="w-full" />
                                    </div>

                                    <div class="flex gap-2 *:flex-1 sm:mt-7">
                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveName">حفظ</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="cancelEditing">إلغاء</x-button>
                                    </div>
                                </form>
                            </td>
                        @else
                            <td class="cell-title">{{ $method->name }}</td>
                            <td data-label="الحالة">
                                @if ($method->is_active)
                                    <x-badge tone="success">فعّالة</x-badge>
                                @else
                                    <x-badge tone="danger">موقوفة</x-badge>
                                @endif
                            </td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button variant="secondary" size="sm" wire:click="startEditing({{ $method->id }})">تعديل الاسم</x-button>

                                    @if ($method->is_active)
                                        <x-button variant="outline-danger" size="sm" wire:click="setActive({{ $method->id }}, false)">إيقاف</x-button>
                                    @else
                                        <x-button variant="outline-success" size="sm" wire:click="setActive({{ $method->id }}, true)">تفعيل</x-button>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <p class="text-sm text-ink-muted">
        الطريقة الموقوفة تختفي من شاشة البيع، وتبقى ظاهرة في الدفعات القديمة. لذلك لا تُحذف الطرق.
    </p>
</div>
