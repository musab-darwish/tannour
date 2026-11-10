<form wire:submit="login" class="flex flex-col gap-5" novalidate>
    <x-form.input
        name="username"
        label="اسم المستخدم"
        autocomplete="username"
        autocapitalize="none"
        spellcheck="false"
        autofocus
        class="text-lg"
        ltr
    />

    <x-form.input
        name="password"
        label="كلمة المرور"
        type="password"
        autocomplete="current-password"
        class="text-lg"
        ltr
    />

    <x-button type="submit" size="lg" class="mt-1 w-full" wire:loading.attr="disabled" wire:target="login">
        دخول
    </x-button>
</form>
