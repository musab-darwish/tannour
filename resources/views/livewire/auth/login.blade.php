<form wire:submit="login" class="flex flex-col gap-5" novalidate>
    <div class="flex flex-col gap-2">
        <label for="username" class="font-medium">اسم المستخدم</label>
        <input
            id="username"
            type="text"
            wire:model="username"
            autocapitalize="none"
            spellcheck="false"
            autocomplete="username"
            autofocus
            dir="ltr"
            @class([
                'rounded-md border bg-surface px-4 py-3 text-end text-lg',
                'border-danger' => $errors->has('username'),
                'border-line' => ! $errors->has('username'),
            ])
            @error('username') aria-invalid="true" aria-describedby="username-error" @enderror
        >
        @error('username')
            <p id="username-error" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror
    </div>

    <div class="flex flex-col gap-2">
        <label for="password" class="font-medium">كلمة المرور</label>
        <input
            id="password"
            type="password"
            wire:model="password"
            autocomplete="current-password"
            dir="ltr"
            @class([
                'rounded-md border bg-surface px-4 py-3 text-end text-lg',
                'border-danger' => $errors->has('password'),
                'border-line' => ! $errors->has('password'),
            ])
            @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
        >
        @error('password')
            <p id="password-error" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror
    </div>

    <x-button type="submit" class="mt-1 w-full py-4 text-lg" wire:loading.attr="disabled" wire:target="login">
        <span wire:loading.remove wire:target="login">دخول</span>
        <span wire:loading wire:target="login">جارٍ الدخول…</span>
    </x-button>
</form>
