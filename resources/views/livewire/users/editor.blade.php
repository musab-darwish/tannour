<form wire:submit="save" class="mx-auto flex max-w-2xl flex-col gap-6" novalidate>
    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-5">
        <h2 class="text-xl font-bold">بيانات المستخدم</h2>

        <x-form.input name="form.name" label="الاسم" autocomplete="off" />

        <x-form.input
            name="form.username"
            label="اسم المستخدم"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            placeholder="sami"
            hint="يكتبه للدخول. حروف إنجليزية صغيرة وأرقام، من 3 إلى 30 خانة."
            ltr
        />

        <x-form.input
            name="form.phone"
            label="رقم الجوال (اختياري)"
            type="tel"
            inputmode="numeric"
            autocomplete="off"
            placeholder="0599000000"
            hint="للتواصل فقط، ولا يُستخدم في الدخول."
            ltr
        />

        <x-form.input
            name="form.password"
            :label="$form->user ? 'كلمة مرور جديدة' : 'كلمة المرور'"
            type="password"
            autocomplete="new-password"
            :hint="$form->user ? 'اتركها فارغة لإبقاء كلمة المرور الحالية.' : '8 خانات على الأقل، فيها حروف وأرقام.'"
            ltr
        />
    </section>

    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-5">
        <div>
            <h2 class="text-xl font-bold">الأدوار</h2>
            <p class="mt-1 text-sm text-ink-muted">يمكن أن يحمل المستخدم أكثر من دور، فيجمع صلاحياتها.</p>
        </div>

        <div class="grid gap-2 sm:grid-cols-2">
            @foreach ($roleOptions as $roleName => $roleLabel)
                <label
                    wire:key="role-{{ $roleName }}"
                    class="flex cursor-pointer items-center gap-3 rounded-md border border-line px-4 py-3 has-checked:border-crust has-checked:bg-wheat-soft"
                >
                    <input type="checkbox" wire:model="form.roles" value="{{ $roleName }}" class="size-5 accent-crust">
                    <span class="font-medium">{{ $roleLabel }}</span>
                </label>
            @endforeach
        </div>

        @error('form.roles')
            <p class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror
        @error('roles')
            <p class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror
    </section>

    @if ($canGrantPermissions)
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-5">
            <div>
                <h2 class="text-xl font-bold">صلاحيات حساسة لهذا المستخدم</h2>
                <p class="mt-1 text-sm text-ink-muted">تُمنح له وحده فوق صلاحيات أدواره، ولا تتأثر بتعديل الأدوار.</p>
            </div>

            <div class="grid gap-2 sm:grid-cols-2">
                @foreach ($sensitivePermissions as $permission)
                    <label
                        wire:key="permission-{{ $permission->value }}"
                        class="flex cursor-pointer items-center gap-3 rounded-md border border-line px-4 py-3 has-checked:border-crust has-checked:bg-wheat-soft"
                    >
                        <input type="checkbox" wire:model="form.permissions" value="{{ $permission->value }}" class="size-5 accent-crust">
                        <span class="font-medium">{{ $permission->label() }}</span>
                    </label>
                @endforeach
            </div>

            @error('permissions')
                <p class="text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </section>
    @endif

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-5">
        <h2 class="text-xl font-bold">الحدود والحالة</h2>

        <x-form.input
            name="form.max_discount_percent"
            label="أقصى خصم (٪)"
            inputmode="decimal"
            placeholder="0"
            hint="يُطبَّق فقط إن كان المستخدم يملك صلاحية إعطاء خصم. صاحب المخبز بلا حد."
            class="max-w-40"
            ltr
        />

        <div class="flex flex-col gap-2">
            <label class="flex cursor-pointer items-center gap-3">
                <input type="checkbox" wire:model="form.is_active" class="size-5 accent-crust">
                <span class="font-medium">الحساب فعّال</span>
            </label>
            <p class="text-sm text-ink-muted">الحساب الموقوف لا يستطيع الدخول، وتبقى سجلاته كما هي.</p>

            @error('is_active')
                <p class="text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </div>
    </section>

    <div class="flex flex-wrap gap-3">
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
        <a
            href="{{ route('users.index') }}"
            class="inline-flex items-center justify-center rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-colors hover:bg-wheat-soft"
        >
            رجوع
        </a>
    </div>
</form>
