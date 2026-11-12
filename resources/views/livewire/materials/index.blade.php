<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <p class="text-ink-muted">المواد في المخزن ورصيد كل منها. الرصيد يُحسب من حركات الدخول والخروج، ولا يُكتب باليد.</p>

    @if ($lowCount > 0)
        <p role="status" class="animate-fade-in rounded-md bg-warning-soft px-4 py-3 text-warning-ink">
            <span class="font-bold">تحت الحد الأدنى (<span class="tabular-nums">{{ $lowCount }}</span>):</span>
            حان وقت الشراء.
        </p>
    @endif

    @if ($canManage)
        <form wire:submit="add" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <h2 class="text-lg font-bold">مادة جديدة</h2>

            <div class="grid gap-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
                <x-form.input name="newName" label="اسم المادة" autocomplete="off" placeholder="مثلاً: خميرة فورية" />

                <x-form.select name="newUnit" label="الوحدة" wire:model="newUnit">
                    @foreach ($units as $unit)
                        <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                    @endforeach
                </x-form.select>

                <x-form.input name="newMinStock" label="الحد الأدنى (اختياري)" inputmode="decimal" autocomplete="off" placeholder="0" ltr />
            </div>

            <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="add">إضافة</x-button>
        </form>
    @endif

    <x-table>
        <thead>
            <tr>
                <th scope="col">المادة</th>
                <th scope="col">الرصيد</th>
                <th scope="col">الحد الأدنى</th>
                <th scope="col">الحالة</th>
                @if ($canManage)
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as ['material' => $material, 'balance' => $balance, 'minimum' => $minimum, 'low' => $low])
                <tr wire:key="material-{{ $material->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => ! $material->is_active])>
                    @if ($editingId === $material->id)
                        <td colspan="5">
                            <form wire:submit="saveEdit" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                <div class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
                                    <x-form.input name="editingName" label="اسم المادة" autocomplete="off" autofocus compact />

                                    @if ($material->isSystem())
                                        <div class="flex flex-col gap-2">
                                            <span class="text-sm font-medium">الوحدة</span>
                                            <span class="py-1.5">{{ $material->unit->label() }} <span class="text-sm text-ink-muted">(ثابتة)</span></span>
                                        </div>
                                    @else
                                        <x-form.select name="editingUnit" label="الوحدة" wire:model="editingUnit" class="py-1.5">
                                            @foreach ($units as $unit)
                                                <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                                            @endforeach
                                        </x-form.select>
                                    @endif

                                    @if ($material->isFlour())
                                        <div class="flex flex-col gap-2">
                                            <span class="text-sm font-medium">الحد الأدنى</span>
                                            <a href="{{ route('settings.index') }}" wire:navigate class="py-1.5 text-sm text-crust underline-offset-4 hover:underline">يُضبط في الإعدادات</a>
                                        </div>
                                    @else
                                        <x-form.input name="editingMinStock" label="الحد الأدنى" inputmode="decimal" autocomplete="off" compact ltr />
                                    @endif
                                </div>

                                <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                    <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveEdit">حفظ</x-button>
                                    <x-button variant="secondary" size="sm" wire:click="cancelEditing">إلغاء</x-button>
                                </div>
                            </form>
                        </td>
                    @else
                        <td class="cell-title">
                            <a href="{{ route('materials.show', $material) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $material->name }}</a>
                        </td>
                        <td data-label="الرصيد">
                            <span @class(['font-bold', 'text-danger-ink' => $low])>
                                <span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($balance) }}</span>
                                {{ $material->unit->symbol() }}
                            </span>
                        </td>
                        <td data-label="الحد الأدنى">
                            @if (bccomp($minimum, '0', 3) > 0)
                                <span><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($minimum) }}</span> {{ $material->unit->symbol() }}</span>
                            @else
                                <span class="text-ink-muted">—</span>
                            @endif
                        </td>
                        <td data-label="الحالة">
                            <span class="inline-flex flex-wrap gap-1">
                                @if (! $material->is_active)
                                    <x-badge tone="neutral">موقوفة</x-badge>
                                @elseif ($low)
                                    <x-badge tone="danger">تحت الحد</x-badge>
                                @else
                                    <x-badge tone="success">متوفرة</x-badge>
                                @endif
                            </span>
                        </td>
                        @if ($canManage)
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button variant="secondary" size="sm" wire:click="startEditing({{ $material->id }})">تعديل</x-button>

                                    @if ($material->isSystem())
                                        {{-- The system relies on it: never switched off. --}}
                                    @elseif ($material->is_active)
                                        <x-confirm
                                            :title="'إيقاف '.$material->name.'؟'"
                                            message="لن تظهر في المشتريات الجديدة، ويبقى رصيدها وحركاتها كما هي. يمكن تفعيلها لاحقاً."
                                            confirm-label="إيقاف"
                                            wire:click="setActive({{ $material->id }}, false)"
                                        >
                                            <x-slot:trigger>
                                                <x-button variant="outline-danger" size="sm">إيقاف</x-button>
                                            </x-slot:trigger>
                                        </x-confirm>
                                    @else
                                        <x-button variant="outline-success" size="sm" wire:click="setActive({{ $material->id }}, true)">تفعيل</x-button>
                                    @endif
                                </div>
                            </td>
                        @endif
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>

    <p class="text-sm text-ink-muted">
        المادة لا تُحذف لأن حركاتها تشير إليها؛ الموقوفة تختفي من المشتريات الجديدة. ووحدة المادة تثبت بعد أول حركة لها.
    </p>
</div>
