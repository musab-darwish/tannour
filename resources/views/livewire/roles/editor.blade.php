<form wire:submit="save" class="mx-auto flex max-w-3xl flex-col gap-6" novalidate>
    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-5">
        <h2 class="text-xl font-bold">الدور</h2>

        @if ($isDefault)
            {{-- The stored name of a default role is fixed; only its permissions change. --}}
            <div>
                <p class="font-medium">{{ $roleLabel }}</p>
                <p class="mt-1 text-sm text-ink-muted">دور جاهز: اسمه ثابت، وصلاحياته قابلة للتعديل.</p>
            </div>
        @else
            <x-form.input name="form.name" label="اسم الدور" autocomplete="off" placeholder="مثلاً: مشرف الوردية" />
        @endif

        @error('role')
            <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror
    </section>

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-5">
        <div>
            <h2 class="text-xl font-bold">الصلاحيات</h2>
            <p class="mt-1 text-sm text-ink-muted">التغيير يسري على كل من يحمل هذا الدور فور الحفظ.</p>
        </div>

        @error('form.permissions')
            <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror

        @foreach ($permissionGroups as $groupLabel => $permissions)
            <fieldset wire:key="group-{{ $loop->index }}" class="flex flex-col gap-2">
                <legend class="mb-2 text-lg font-bold">{{ $groupLabel }}</legend>

                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($permissions as $permission)
                        <label
                            wire:key="permission-{{ $permission->value }}"
                            class="flex cursor-pointer items-center gap-3 rounded-md border border-line px-4 py-3 has-checked:border-crust has-checked:bg-wheat-soft"
                        >
                            <input type="checkbox" wire:model="form.permissions" value="{{ $permission->value }}" class="size-5 accent-crust">
                            <span class="font-medium">{{ $permission->label() }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
    </section>

    <div class="flex flex-wrap gap-3">
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
        <a
            href="{{ route('roles.index') }}"
            class="inline-flex items-center justify-center rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-colors hover:bg-wheat-soft"
        >
            رجوع
        </a>
    </div>
</form>
