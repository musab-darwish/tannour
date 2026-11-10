<form wire:submit="login" class="flex flex-col gap-5" novalidate>
    <div class="flex flex-col gap-2">
        <label for="phone" class="font-medium">رقم الجوال</label>
        <input
            id="phone"
            type="tel"
            wire:model="phone"
            inputmode="numeric"
            autocomplete="username"
            autofocus
            dir="ltr"
            placeholder="0599000000"
            @class([
                'rounded-md border bg-surface px-4 py-3 text-end text-lg tabular-nums placeholder:text-ink-muted/50',
                'border-danger' => $errors->has('phone'),
                'border-line' => ! $errors->has('phone'),
            ])
            @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror
        >
        @error('phone')
            <p id="phone-error" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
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
