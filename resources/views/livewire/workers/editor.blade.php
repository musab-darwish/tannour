<div class="mx-auto flex max-w-2xl flex-col gap-6">
    <form wire:submit="save" class="flex flex-col gap-6" novalidate>
        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div class="grid gap-5 sm:grid-cols-2">
                <x-form.input name="form.name" label="اسم العامل" autocomplete="off" placeholder="مثلاً: أبو محمد الخبّاز" />
                <x-form.input name="form.job" label="الوظيفة" autocomplete="off" placeholder="مثلاً: خبّاز، عجّان، بائع" />
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <x-form.input name="form.phone" label="الجوال (اختياري)" type="tel" inputmode="numeric" autocomplete="off" ltr />
                <x-form.input name="form.started_on" label="بدأ العمل في" type="date" ltr />
            </div>

            <x-form.select name="form.pay_frequency" label="يُصرف أجره" wire:model="form.pay_frequency">
                @foreach ($frequencies as $frequency)
                    <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                @endforeach
            </x-form.select>
        </section>

        @unless ($form->worker)
            <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
                <div>
                    <h2 class="text-lg font-bold">الأجر</h2>
                    <p class="text-sm text-ink-muted">يبدأ من يوم بدء العمل. يتغيّر لاحقاً بأجر جديد من يوم محدد، ولا يتغيّر ما حُسب قبله.</p>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <x-form.select name="form.wage_type" label="نوع الأجر" wire:model="form.wage_type">
                        @foreach ($wageTypes as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </x-form.select>
                    <x-form.input name="form.wage" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                </div>
            </section>
        @endunless

        <x-form.actions>
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
            <x-button-link :href="route('workers.index')" variant="secondary">رجوع</x-button-link>
        </x-form.actions>
    </form>

    @if ($form->worker)
        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div>
                <h2 class="text-lg font-bold">الأجر</h2>
                <p class="text-sm text-ink-muted">الأجر لا يُعدَّل: الزيادة، أو تصحيح خطأ، أجر جديد من يوم محدد. ما قبل ذلك اليوم يبقى على الأجر القديم.</p>
            </div>

            <ol class="flex flex-col divide-y divide-line rounded-md border border-line">
                @foreach ($wages as $wage)
                    <li wire:key="wage-{{ $wage->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2.5">
                        <div class="flex items-center gap-2">
                            <x-money :amount="$wage->amount" class="font-bold" />
                            <span class="text-sm text-ink-muted">{{ $wage->type->per() }}</span>
                            @if ($currentWage?->is($wage))
                                <x-badge tone="success">الحالي</x-badge>
                            @elseif ($wage->starts_on->isAfter($today))
                                <x-badge tone="warning">لاحقاً</x-badge>
                            @endif
                        </div>
                        <p class="text-sm text-ink-muted">
                            من {{ $wage->starts_on->translatedFormat('j F Y') }}، أدخله {{ $wage->createdBy->name }}
                        </p>
                    </li>
                @endforeach
            </ol>

            <form wire:submit="changeWage" class="flex flex-col gap-4 border-t border-line pt-5" novalidate>
                <h3 class="font-bold">أجر جديد</h3>

                <div class="grid gap-4 sm:grid-cols-3">
                    <x-form.select name="newWageType" label="نوع الأجر" wire:model="newWageType">
                        @foreach ($wageTypes as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </x-form.select>
                    <x-form.input name="newWage" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                    <x-form.input name="newWageFrom" label="يبدأ من" type="date" ltr />
                </div>

                <x-button type="submit" variant="secondary" class="sm:w-fit" wire:loading.attr="disabled" wire:target="changeWage">حفظ الأجر الجديد</x-button>
            </form>
        </section>
    @endif
</div>
