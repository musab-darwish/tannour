{{--
    The frame of every error page (403, 404, 419, 429, 500, 503, and the
    4xx / 5xx fallbacks). Laravel shows these when APP_DEBUG is off.

    Standalone on purpose: no Livewire, no session or database calls, no
    signed-in user. An error page must still render when the thing that
    failed is the database or the session.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta name="robots" content="noindex">

        <title>@yield('title') — {{ config('app.name') }}</title>

        <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">

        @fonts
        @vite(['resources/css/app.css'])
    </head>
    <body class="bg-dough font-sans text-ink antialiased">
        <main class="flex min-h-screen flex-col items-center justify-center gap-6 p-4">
            <p class="flex animate-fade-in items-center gap-3 font-display text-5xl font-black text-crust">
                <x-logo class="size-12" />
                {{ config('app.name') }}
            </p>

            <section class="w-full max-w-md animate-toast-in rounded-lg border border-line bg-surface p-6 text-center shadow-sm shadow-ink/5" aria-labelledby="error-title">
                <p class="inline-block rounded-md bg-wheat-soft px-3 py-1 font-display text-3xl font-black text-ink tabular-nums" dir="ltr">@yield('code')</p>
                <h1 id="error-title" class="mt-2 text-2xl font-bold">@yield('title')</h1>
                <p class="mt-3 text-ink-muted">@yield('message')</p>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-center">
                    @hasSection('actions')
                        @yield('actions')
                    @else
                        <a href="{{ url('/') }}" class="inline-flex items-center justify-center rounded-md bg-crust px-5 py-3 font-medium text-white transition-colors duration-150 hover:bg-crust-hover">الصفحة الرئيسية</a>
                    @endif
                </div>
            </section>
        </main>
    </body>
</html>
