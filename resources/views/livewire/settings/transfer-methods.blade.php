<div class="mx-auto flex max-w-3xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">البنوك والمحافظ التي يقبل المخبز التحويل عليها، وأين تصل الأموال.</p>

        <x-button-link :href="route('settings.index')" variant="secondary" size="sm">رجوع للإعدادات</x-button-link>
    </div>

    <form wire:submit="add" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">طريقة جديدة</h2>

        <x-form.input name="newName" label="اسم البنك أو المحفظة" autocomplete="off" placeholder="مثلاً: بنك القدس" />

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.input name="newHolder" label="صاحب الحساب (اختياري)" autocomplete="off" />
            <x-form.input name="newNumber" label="رقم الحساب أو المحفظة (اختياري)" autocomplete="off" ltr />
        </div>

        <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="add">إضافة</x-button>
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
                    <th scope="col">صاحب الحساب</th>
                    <th scope="col">رقم الحساب</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($methods as $method)
                    <tr wire:key="method-{{ $method->id }}" wire:transition class="transition-colors md:hover:bg-dough/60">
                        @if ($editingId === $method->id && $confirmingNumber)
                            {{-- This number is where the bakery's money arrives: say exactly what changes. --}}
                            <td colspan="5">
                                <div class="flex w-full animate-fade-in flex-col gap-3">
                                    <p role="alert" class="rounded-md bg-warning-soft px-3 py-2.5 font-medium leading-relaxed text-warning-ink">
                                        سيتغير الحساب الذي تصل إليه تحويلات «{{ $editingName }}». تأكد أن الرقم الجديد صحيح وأنه للمخبز.
                                    </p>

                                    <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5">
                                        <dt class="text-ink-muted">الرقم الحالي</dt>
                                        <dd class="break-all"><span dir="ltr" class="tabular-nums">{{ $method->account_number }}</span></dd>
                                        <dt class="text-ink-muted">الرقم الجديد</dt>
                                        <dd class="font-bold break-all"><span dir="ltr" class="tabular-nums">{{ $editingNumber !== '' ? $editingNumber : '—' }}</span></dd>
                                    </dl>

                                    <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                        <x-button size="sm" wire:click="confirmNumberChange">تأكيد التغيير</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="backToEdit">رجوع</x-button>
                                    </div>
                                </div>
                            </td>
                        @elseif ($editingId === $method->id)
                            <td colspan="5">
                                <form wire:submit="saveEdit" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                    <x-form.input name="editingName" label="اسم البنك أو المحفظة" autocomplete="off" autofocus compact />

                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <x-form.input name="editingHolder" label="صاحب الحساب" autocomplete="off" compact />
                                        <x-form.input name="editingNumber" label="رقم الحساب أو المحفظة" autocomplete="off" compact ltr />
                                    </div>

                                    <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveEdit">حفظ</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="cancelEditing">إلغاء</x-button>
                                    </div>
                                </form>
                            </td>
                        @else
                            <td class="cell-title">{{ $method->name }}</td>
                            <td data-label="صاحب الحساب">{{ $method->account_holder ?? '—' }}</td>
                            <td data-label="رقم الحساب"><span dir="ltr" class="tabular-nums break-all">{{ $method->account_number ?? '—' }}</span></td>
                            <td data-label="الحالة">
                                @if ($method->is_active)
                                    <x-badge tone="success">فعّالة</x-badge>
                                @else
                                    <x-badge tone="danger">موقوفة</x-badge>
                                @endif
                            </td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button variant="secondary" size="sm" wire:click="startEditing({{ $method->id }})">تعديل</x-button>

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
