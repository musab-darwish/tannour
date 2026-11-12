<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <p class="text-ink-muted">من يشتري منهم المخبز: المطحنة، موزّع الخميرة، المحل المجاور. اضغط اسم المورد لكشف حسابه والدفع له.</p>

    <form wire:submit="add" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">مورد جديد</h2>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.input name="newName" label="اسم المورد" autocomplete="off" placeholder="مثلاً: مطحنة القدس" />
            <x-form.input name="newPhone" label="الجوال (اختياري)" type="tel" inputmode="numeric" autocomplete="off" ltr />
        </div>

        <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="add">إضافة</x-button>
    </form>

    @if ($suppliers->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            لا يوجد موردون بعد. أضف أول مورد لتسجّل مشترياته.
        </div>
    @else
        <x-table>
            <thead>
                <tr>
                    <th scope="col">المورد</th>
                    <th scope="col">الجوال</th>
                    <th scope="col">المستحق له</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($suppliers as $supplier)
                    <tr wire:key="supplier-{{ $supplier->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => ! $supplier->is_active])>
                        @if ($editingId === $supplier->id)
                            <td colspan="5">
                                <form wire:submit="saveEdit" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <x-form.input name="editingName" label="اسم المورد" autocomplete="off" autofocus compact />
                                        <x-form.input name="editingPhone" label="الجوال" type="tel" inputmode="numeric" autocomplete="off" compact ltr />
                                    </div>

                                    <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveEdit">حفظ</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="cancelEditing">إلغاء</x-button>
                                    </div>
                                </form>
                            </td>
                        @else
                            <td class="cell-title">
                                <a href="{{ route('suppliers.show', $supplier) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $supplier->name }}</a>
                            </td>
                            <td data-label="الجوال">
                                @if ($supplier->phone)
                                    <a href="tel:{{ $supplier->phone }}" dir="ltr" class="tabular-nums text-crust underline-offset-4 hover:underline">{{ $supplier->phone }}</a>
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td data-label="المستحق له">
                                @php
                                    $owed = bcadd((string) ($supplier->owed ?? '0'), '0', 2);
                                @endphp
                                @if (bccomp($owed, '0', 2) > 0)
                                    <x-money :amount="$owed" class="font-bold text-danger-ink" />
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td data-label="الحالة">
                                @if ($supplier->is_active)
                                    <x-badge tone="success">نشط</x-badge>
                                @else
                                    <x-badge tone="neutral">مؤرشف</x-badge>
                                @endif
                            </td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button variant="secondary" size="sm" wire:click="startEditing({{ $supplier->id }})">تعديل</x-button>

                                    @if ($supplier->is_active)
                                        <x-confirm
                                            :title="'أرشفة '.$supplier->name.'؟'"
                                            message="لن يظهر في المشتريات الجديدة، وتبقى مشترياته ودفعاته كما هي. يمكن إعادته لاحقاً."
                                            confirm-label="أرشفة"
                                            wire:click="setActive({{ $supplier->id }}, false)"
                                        >
                                            <x-slot:trigger>
                                                <x-button variant="outline-danger" size="sm">أرشفة</x-button>
                                            </x-slot:trigger>
                                        </x-confirm>
                                    @else
                                        <x-button variant="outline-success" size="sm" wire:click="setActive({{ $supplier->id }}, true)">إعادة</x-button>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
</div>
