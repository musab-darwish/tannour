<form wire:submit="save" class="mx-auto flex max-w-2xl flex-col gap-6" novalidate>
    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <x-form.select name="form.sponsor_id" label="الجهة الداعمة" wire:model="form.sponsor_id">
            <option value="">اختر...</option>
            @foreach ($sponsors as $sponsor)
                <option value="{{ $sponsor->id }}">{{ $sponsor->name }}</option>
            @endforeach
        </x-form.select>

        <x-form.input name="form.name" label="اسم المبادرة" autocomplete="off" placeholder="مثلاً: خبز لمراكز الإيواء" />

        <div class="grid gap-5 sm:grid-cols-2">
            <x-form.input name="form.starts_on" label="من تاريخ" type="date" ltr />
            <x-form.input name="form.ends_on" label="حتى تاريخ (اختياري)" type="date" hint="فارغ: مستمرة حتى تحدد نهايتها." ltr />
        </div>

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-2 font-medium">طريقة التوزيع</legend>

            <div class="grid gap-2 sm:grid-cols-3">
                @foreach ($distributions as $option)
                    <label class="flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-3 transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                        <input type="radio" wire:model.live="form.distribution" value="{{ $option->value }}" class="size-4 accent-crust">
                        <span class="font-medium">{{ $option->label() }}</span>
                    </label>
                @endforeach
            </div>

            @error('form.distribution')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </fieldset>

        @if ($form->isSold())
            <div class="grid animate-fade-in gap-5 sm:grid-cols-2">
                <x-form.input name="form.subsidized_price" label="سعر الكيلو المدعوم" inputmode="decimal" autocomplete="off" ltr />
                <x-form.input name="form.per_person_limit_kg" label="حد الشخص في اليوم، كغ (اختياري)" inputmode="decimal" autocomplete="off" hint="لوقت الشح: يطلب الكاشير رقم الهوية. فارغ: بلا حد." ltr />
            </div>
        @endif
    </section>

    <x-form.actions>
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
        <x-button-link :href="route('initiatives.index')" variant="secondary">رجوع</x-button-link>
    </x-form.actions>
</form>
