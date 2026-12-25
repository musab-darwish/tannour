<form wire:submit="save" class="mx-auto flex max-w-2xl flex-col gap-6" novalidate>
    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <fieldset class="flex flex-col gap-2">
            <legend class="mb-2 font-medium">النوع</legend>

            <div class="grid grid-cols-2 gap-2">
                @foreach ($types as $option)
                    <label class="flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-3 transition-colors has-checked:border-crust has-checked:bg-wheat-soft has-disabled:cursor-not-allowed has-disabled:opacity-60">
                        <input type="radio" wire:model.live="form.type" value="{{ $option->value }}" class="size-4 accent-crust" @disabled($typeLocked)>
                        <span class="font-medium">{{ $option->label() }}</span>
                    </label>
                @endforeach
            </div>

            <p class="text-sm text-ink-muted">
                {{ $form->isInstitution()
                    ? 'المؤسسة وحدها يُسمح لها بالدفع لاحقاً أو على دفعات.'
                    : 'الفرد يدفع دائماً كاملاً وفوراً، ولا دَين عليه.' }}
                @if ($typeLocked)
                    لا يتغير النوع بعد صدور أول فاتورة.
                @endif
            </p>

            @error('form.type')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </fieldset>

        <x-form.input name="form.name" :label="$form->isInstitution() ? 'اسم المؤسسة' : 'الاسم'" autocomplete="off" />

        <div class="flex flex-col gap-2">
            <x-form.input
                name="form.phone"
                label="الجوال"
                type="tel"
                inputmode="numeric"
                autocomplete="off"
                placeholder="0599000000"
                blur
                ltr
            />

            {{-- Not an error: relatives may share a phone. Usually it is the same person entered twice. --}}
            @if ($samePhone->isNotEmpty())
                <div role="status" class="animate-fade-in rounded-md bg-warning-soft px-3 py-2.5 text-sm text-warning-ink">
                    <p class="font-medium">يوجد عميل بنفس الرقم، تأكد أنه ليس الشخص نفسه:</p>
                    <ul class="mt-1 list-inside list-disc">
                        @foreach ($samePhone as $match)
                            <li wire:key="same-{{ $match->id }}">
                                <a href="{{ route('customers.edit', $match) }}" wire:navigate class="underline underline-offset-4">{{ $match->name }}</a>
                                ({{ $match->type->label() }})
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        @if ($form->isInstitution())
            <div class="grid animate-fade-in gap-5 sm:grid-cols-2">
                <x-form.input name="form.contact_person" label="الشخص المسؤول (اختياري)" autocomplete="off" />
                <x-form.input name="form.address" label="عنوان التسليم (اختياري)" autocomplete="off" />
                <x-form.input
                    name="form.payment_terms_days"
                    label="مهلة الدفع بالأيام (اختياري)"
                    inputmode="numeric"
                    autocomplete="off"
                    :placeholder="$defaultTerms"
                    :hint="'تُستحق فاتورة كل تسليم بعد هذه الأيام. فارغة: الافتراضية ('.\App\Support\Arabic::count((int) $defaultTerms, 'يوم واحد', 'يومان', 'أيام', 'يوماً').'). صفر: يوم التسليم.'"
                    ltr
                />

                @if ($mayLimit)
                    <x-form.input
                        name="form.credit_limit"
                        label="حد الدين بالشيكل (اختياري)"
                        inputmode="decimal"
                        autocomplete="off"
                        hint="أكثر ما يكون عليها مع طلباتها المفتوحة، فيُرفض الطلب الذي يتجاوزه. فارغ: بلا حد."
                        ltr
                    />
                @elseif ($form->credit_limit !== '')
                    {{-- Set by whoever may set debt limits; shown, not changed, here. --}}
                    <div class="flex flex-col gap-1">
                        <p class="font-medium">حد الدين</p>
                        <p class="text-lg font-bold"><x-money :amount="$form->credit_limit" /></p>
                        <p class="text-sm text-ink-muted">يضبطه من يملك صلاحية «{{ \App\Enums\Permission::SetCreditLimits->label() }}».</p>
                    </div>
                @endif
            </div>
        @endif

        <div class="flex flex-col gap-2">
            <label for="form-notes" class="font-medium">ملاحظات (اختياري)</label>
            <textarea
                id="form-notes"
                wire:model="form.notes"
                rows="3"
                @class([
                    'rounded-md border bg-surface px-4 py-3 transition-[border-color,box-shadow] duration-150 focus:ring-3 focus:outline-none',
                    'border-danger focus:ring-danger/20' => $errors->has('form.notes'),
                    'border-line hover:border-ink-muted/40 focus:border-crust focus:ring-crust/20' => ! $errors->has('form.notes'),
                ])
            ></textarea>
            @error('form.notes')
                <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </div>
    </section>

    <x-form.actions>
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
        <x-button-link :href="route('customers.index')" variant="secondary">رجوع</x-button-link>
    </x-form.actions>
</form>
