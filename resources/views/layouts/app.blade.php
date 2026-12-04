<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ isset($title) ? $title.' — '.config('app.name') : config('app.name') }}</title>

        <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @livewireStyles
    </head>
    <body class="bg-dough font-sans text-ink antialiased">
        <x-layout.demo-banner />

        <div
            x-data="{ navOpen: false }"
            x-on:keydown.escape.window="navOpen = false"
            {{-- The page behind the open drawer must not scroll. --}}
            x-effect="document.documentElement.classList.toggle('max-lg:overflow-hidden', navOpen)"
            class="flex min-h-screen"
        >
            <x-layout.sidebar />

            <div class="flex min-w-0 flex-1 flex-col">
                <header class="flex h-16 items-center gap-3 border-b border-line bg-surface px-4 lg:px-8">
                    <button
                        type="button"
                        x-on:click="navOpen = true"
                        class="rounded-sm p-2 text-ink transition-colors hover:bg-wheat-soft lg:hidden"
                        aria-label="فتح القائمة"
                    >
                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <path d="M4 7h16M4 12h16M4 17h16" />
                        </svg>
                    </button>

                    <h1 wire:transition.navigate="page-title" class="truncate text-2xl font-bold">
                        {{ $title ?? config('app.name') }}
                    </h1>

                    <p class="ms-auto shrink-0 text-sm text-ink-muted max-sm:hidden">{{ now()->translatedFormat('l j F Y') }}</p>

                    {{-- On smaller screens the account links live at the bottom of the drawer instead. --}}
                    @auth
                        <div class="flex shrink-0 items-center gap-3 border-s border-line ps-4 max-lg:hidden">
                            <a
                                href="{{ route('password.edit') }}"
                                wire:navigate
                                class="rounded-sm font-medium underline-offset-4 hover:underline"
                                title="تغيير كلمة المرور"
                                data-test="current-user"
                            >{{ auth()->user()->name }}</a>

                            {{-- Signing out changes state, so it is a POST with a CSRF token, never a link. --}}
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <x-button type="submit" variant="secondary" size="sm">خروج</x-button>
                            </form>
                        </div>
                    @endauth
                </header>

                <main class="flex-1 p-4 lg:p-8">
                    {{-- Named for the page-change transition (see app.css). --}}
                    <div wire:transition.navigate="page">
                        {{ $slot }}
                    </div>
                </main>
            </div>
        </div>

        <x-toasts />

        @livewireScripts
    </body>
</html>
