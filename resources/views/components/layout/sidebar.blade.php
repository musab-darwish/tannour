{{--
    Main navigation. Expects an Alpine `navOpen` flag from the layout:
    below the `lg` breakpoint the sidebar is an overlay that opens on demand,
    from `lg` up it is always visible beside the content.
--}}
<div
    x-cloak
    x-show="navOpen"
    x-on:click="navOpen = false"
    class="fixed inset-0 z-30 bg-ink/40 lg:hidden"
    aria-hidden="true"
></div>

<aside
    x-bind:class="{ 'hidden': ! navOpen, 'flex': navOpen }"
    class="fixed inset-y-0 start-0 z-40 hidden w-64 shrink-0 flex-col border-e border-line bg-surface lg:static lg:flex"
>
    <div class="flex h-16 items-center justify-between border-b border-line px-5">
        <a href="{{ route('home') }}" class="font-display text-3xl font-bold text-crust">
            {{ config('app.name') }}
        </a>

        <button
            type="button"
            x-on:click="navOpen = false"
            class="rounded-sm p-2 text-ink-muted hover:bg-wheat-soft lg:hidden"
            aria-label="إغلاق القائمة"
        >
            <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M5 5l10 10M15 5L5 15" />
            </svg>
        </button>
    </div>

    <nav class="flex flex-1 flex-col gap-1 overflow-y-auto p-3" aria-label="القائمة الرئيسية">
        {{-- Sections are added here as their screens get built. --}}
        <x-layout.nav-link :href="route('home')" :active="request()->routeIs('home')">
            الرئيسية
        </x-layout.nav-link>

        {{-- A link only shows for users who may open the screen behind it. --}}
        @can(\App\Enums\Permission::ManageUsers->value)
            <x-layout.nav-link :href="route('users.index')" :active="request()->routeIs('users.*')">
                المستخدمون
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManageRoles->value)
            <x-layout.nav-link :href="route('roles.index')" :active="request()->routeIs('roles.*')">
                الأدوار والصلاحيات
            </x-layout.nav-link>
        @endcan
    </nav>
</aside>
