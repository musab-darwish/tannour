<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">زبائن خدمة الطحين والمؤسسات. الزبون العابر في البيع المباشر لا يُسجَّل.</p>

        <div class="flex gap-2 max-sm:w-full max-sm:*:flex-1">
            <x-button-link :href="route('customers.create')">عميل جديد</x-button-link>
            <x-button-link :href="route('customers.create', ['type' => 'institution'])" variant="secondary">مؤسسة جديدة</x-button-link>
        </div>
    </div>

    <section class="grid grid-cols-2 gap-3 rounded-lg border border-line bg-surface p-4 md:grid-cols-[minmax(0,1fr)_auto_auto] md:items-end" aria-label="بحث وتصفية">
        <div class="col-span-2 md:col-span-1">
            <label for="search" class="mb-2 block text-sm font-medium">بحث</label>
            <input
                id="search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="الاسم أو رقم الجوال"
                autocomplete="off"
                class="w-full rounded-md border border-line bg-surface px-3 py-2.5 transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none"
            >
        </div>

        <x-form.select name="type" label="النوع" wire:model.live="type">
            <option value="">الكل</option>
            @foreach ($types as $option)
                <option value="{{ $option->value }}">{{ $option->pluralLabel() }}</option>
            @endforeach
        </x-form.select>

        <label class="flex cursor-pointer items-center gap-2 self-end rounded-md border border-line px-3 py-2.5 has-checked:border-crust has-checked:bg-wheat-soft">
            <input type="checkbox" wire:model.live="showArchived" class="size-4 accent-crust">
            <span class="text-sm font-medium">إظهار المؤرشفين</span>
        </label>
    </section>

    <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="search, type, showArchived, setActive, nextPage, previousPage">
        @if ($customers->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
                <p class="text-lg font-bold">{{ $filtering ? 'لا نتائج' : 'لا يوجد عملاء بعد' }}</p>
                <p class="mt-1 text-ink-muted">
                    {{ $filtering ? 'جرّب اسماً أو رقماً آخر.' : 'أضف أول مؤسسة أو زبون.' }}
                </p>
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الاسم</th>
                        <th scope="col">النوع</th>
                        <th scope="col">الجوال</th>
                        <th scope="col">الشخص المسؤول</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($customers as $customer)
                        <tr wire:key="customer-{{ $customer->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => ! $customer->is_active])>
                            <td class="cell-title">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span>{{ $customer->name }}</span>
                                    @unless ($customer->is_active)
                                        <x-badge>مؤرشف</x-badge>
                                    @endunless
                                </div>
                            </td>
                            <td data-label="النوع">
                                {{-- Neutral: status colors (green, amber, red) keep their one meaning. --}}
                                <x-badge>{{ $customer->type->label() }}</x-badge>
                            </td>
                            <td data-label="الجوال">
                                <a href="tel:{{ $customer->phone }}" dir="ltr" class="tabular-nums underline-offset-4 hover:underline">{{ $customer->phone }}</a>
                            </td>
                            {{-- Institutions only: on a phone card, an individual has no such row. --}}
                            <td data-label="الشخص المسؤول" @class(['max-md:hidden' => ! $customer->isInstitution()])>{{ $customer->contact_person ?? '—' }}</td>
                            <td class="cell-actions">
                                <div class="flex flex-wrap gap-2 md:justify-end">
                                    @if ($customer->isInstitution())
                                        @can('viewStatement', $customer)
                                            <x-button-link :href="route('institutions.statement', $customer)" variant="secondary" size="sm">كشف</x-button-link>
                                        @endcan
                                        @if ($canTakePayments)
                                            <x-button-link :href="route('institutions.payments.create', $customer)" size="sm">دفعة</x-button-link>
                                        @endif
                                    @endif
                                    <x-button-link :href="route('customers.edit', $customer)" variant="secondary" size="sm">تعديل</x-button-link>

                                    @if ($customer->is_active)
                                        <x-button variant="outline-danger" size="sm" wire:click="setActive({{ $customer->id }}, false)">أرشفة</x-button>
                                    @else
                                        <x-button variant="outline-success" size="sm" wire:click="setActive({{ $customer->id }}, true)">إعادة</x-button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>

    <x-pagination :paginator="$customers" />
</div>
