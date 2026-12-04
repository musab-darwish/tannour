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

        {{-- Layout for signed-out pages: a single centered card, no navigation. --}}
        <main class="flex min-h-screen flex-col items-center justify-center gap-6 p-4">
            <div class="animate-fade-in text-center">
                <p class="flex items-center justify-center gap-3 font-display text-6xl font-black text-crust">
                    <x-logo class="size-16" />
                    {{ config('app.name') }}
                </p>
                <p class="mt-2 text-ink-muted">نظام إدارة المخبز البلدي</p>
            </div>

            <div class="w-full max-w-sm animate-toast-in rounded-lg border border-line bg-surface p-6 shadow-sm shadow-ink/5">
                <h1 class="mb-5 text-2xl font-bold">{{ $title ?? '' }}</h1>

                {{ $slot }}
            </div>
        </main>

        <x-toasts />

        @livewireScripts
    </body>
</html>
