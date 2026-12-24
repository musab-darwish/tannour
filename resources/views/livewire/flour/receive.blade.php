<form wire:submit="save" class="mx-auto flex max-w-2xl flex-col gap-6" novalidate>
    {{-- The customer --}}
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="customer-title">
        <h2 id="customer-title" class="text-lg font-bold">الزبون</h2>

        @if ($customer)
            <div class="flex animate-fade-in flex-wrap items-center justify-between gap-3 rounded-md bg-wheat-soft px-4 py-3">
                <p>
                    <span class="font-bold">{{ $customer->name }}</span>
                    <span dir="ltr" class="text-ink-muted tabular-nums">{{ $customer->phone }}</span>
                </p>
                <x-button variant="ghost" size="sm" wire:click="changeCustomer">تغيير</x-button>
            </div>
        @elseif ($addingCustomer)
            <div class="grid animate-fade-in gap-4 sm:grid-cols-2">
                <x-form.input name="newName" label="اسم الزبون" autocomplete="off" />
                <x-form.input name="newPhone" label="الجوال" type="tel" inputmode="numeric" autocomplete="off" placeholder="0599000000" ltr />
            </div>
        @else
            <div class="relative flex flex-col gap-2">
                <x-form.input
                    name="customerSearch"
                    label="ابحث بالجوال أو الاسم"
                    type="search"
                    autocomplete="off"
                    placeholder="0599..."
                    live
                />

                @if ($matches->isNotEmpty())
                    <ul class="flex animate-fade-in flex-col divide-y divide-line rounded-md border border-line" aria-label="نتائج البحث">
                        @foreach ($matches as $match)
                            <li wire:key="match-{{ $match->id }}">
                                <button type="button" wire:click="chooseCustomer({{ $match->id }})" class="flex w-full items-center justify-between gap-3 px-4 py-3 text-start transition-colors hover:bg-wheat-soft">
                                    <span class="font-medium">{{ $match->name }}</span>
                                    <span dir="ltr" class="text-sm text-ink-muted tabular-nums">{{ $match->phone }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canAddCustomer && mb_strlen(trim($customerSearch)) >= 2)
                    <div>
                        <x-button variant="secondary" size="sm" wire:click="startAddingCustomer">زبون جديد غير مسجل</x-button>
                    </div>
                @endif
            </div>

            @error('customer')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        @endif
    </section>

    {{-- The flour --}}
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="flour-title">
        <h2 id="flour-title" class="text-lg font-bold">الطحين</h2>

        <x-form.input name="flourKg" label="الوزن على الميزان (كغ)" inputmode="decimal" autocomplete="off" placeholder="0.000" live ltr />

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-2 font-medium">الأجرة</legend>
            <div class="grid grid-cols-2 gap-2">
                @foreach ($modes as $mode)
                    <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                        <input type="radio" wire:model.live="pricingMode" value="{{ $mode->value }}" class="sr-only">
                        {{ $mode->label() }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        @if ($pricingMode === 'bag')
            <x-form.input name="bagsCount" label="عدد الأكياس الكاملة" inputmode="numeric" autocomplete="off" class="max-w-40" live ltr />

            @if ($exceedsBags)
                <p role="alert" class="animate-fade-in rounded-md bg-warning-soft px-3 py-2.5 text-sm font-medium text-warning-ink">
                    الوزن أكبر من {{ \App\Support\Arabic::count($bagsCount, 'كيس واحد كامل', 'كيسين كاملين', 'أكياس كاملة', 'كيساً كاملاً') }}. الأعدل أن يُحاسَب الزبون بالكيلو.
                </p>
            @endif
        @endif
    </section>

    <x-form.actions>
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">استلام</x-button>
        <x-button-link :href="route('flour.index')" variant="secondary">رجوع</x-button-link>
    </x-form.actions>
</form>
