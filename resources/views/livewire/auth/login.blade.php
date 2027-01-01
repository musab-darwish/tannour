{{-- One root, whichever way in: Livewire binds the form and the cards only inside it. --}}
<div>
    @if ($demoAccounts !== null)
        {{-- The demo site: a role instead of a password. --}}
        <div class="flex flex-col gap-3">
            <p class="text-ink-muted">اختر من تكون في المخبز:</p>

            @foreach ($demoAccounts as $account)
                <x-button variant="secondary" class="w-full" wire:key="{{ $account->username }}" wire:click="enterAs('{{ $account->username }}')" wire:loading.attr="disabled">
                    <span class="flex flex-col">
                        <span class="font-bold">{{ \App\Enums\DefaultRole::labelFor($account->roles->first()?->name ?? '') }}</span>
                        <span class="text-sm font-normal text-ink-muted">{{ \App\Support\DemoMode::ACCOUNTS[$account->username] }}</span>
                    </span>
                </x-button>
            @endforeach
        </div>
    @else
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
    @endif
</div>
