{{--
    Main navigation. Expects an Alpine `navOpen` flag from the layout:
    below the `lg` breakpoint the sidebar is a drawer that slides in from
    the start side (the right, in Arabic); from `lg` up it always sits
    beside the content.
--}}
<div
    x-cloak
    x-show="navOpen"
    x-transition.opacity.duration.200ms
    x-on:click="navOpen = false"
    class="fixed inset-0 z-30 bg-ink/40 lg:hidden"
    aria-hidden="true"
></div>

{{--
    Closed on small screens = pushed off the start edge and `invisible`, so
    its links cannot be reached with Tab. `visibility` switches at the end
    of the slide, so the closing movement stays visible.
--}}
<aside
    x-bind:class="{ 'max-lg:translate-x-full max-lg:invisible': ! navOpen }"
    class="fixed inset-y-0 start-0 z-40 flex w-64 shrink-0 flex-col border-e border-line bg-surface transition-[translate,visibility] duration-250 ease-out max-lg:invisible max-lg:translate-x-full lg:static"
>
    <div class="flex h-16 items-center justify-between border-b border-line px-5">
        <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-2 font-display text-3xl font-black text-crust">
            <x-logo class="size-9" />
            {{ config('app.name') }}
        </a>

        <button
            type="button"
            x-on:click="navOpen = false"
            class="rounded-sm p-2 text-ink-muted transition-colors hover:bg-wheat-soft lg:hidden"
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
        @can(\App\Enums\Permission::CreateSales->value)
            <x-layout.nav-link :href="route('sell')" :active="request()->routeIs('sell')">
                البيع
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\FlourDeposit::class)
            <x-layout.nav-link :href="route('flour.index')" :active="request()->routeIs('flour.*')">
                خدمة الطحين
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::RecordProduction->value)
            <x-layout.nav-link :href="route('production.record')" :active="request()->routeIs('production.record')">
                الإنتاج
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::VerifyProduction->value)
            <x-layout.nav-link :href="route('production.verify')" :active="request()->routeIs('production.verify')">
                تأكيد الإنتاج
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\ProductionBatch::class)
            <x-layout.nav-link :href="route('production.day')" :active="request()->routeIs('production.day')">
                إنتاج اليوم
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::PerformProductCount->value)
            <x-layout.nav-link :href="route('product-counts.index')" :active="request()->routeIs('product-counts.*')">
                مطابقة الخبز
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\Material::class)
            <x-layout.nav-link :href="route('materials.index')" :active="request()->routeIs('materials.*')">
                المخزون
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\StockCount::class)
            <x-layout.nav-link :href="route('stock-counts.index')" :active="request()->routeIs('stock-counts.*')">
                الجرد
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManagePurchases->value)
            <x-layout.nav-link :href="route('purchases.index')" :active="request()->routeIs('purchases.*')">
                المشتريات
            </x-layout.nav-link>

            <x-layout.nav-link :href="route('suppliers.index')" :active="request()->routeIs('suppliers.*')">
                الموردون
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\Order::class)
            <x-layout.nav-link :href="route('orders.index')" :active="request()->routeIs('orders.*')">
                طلبات المؤسسات
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManageInitiatives->value)
            <x-layout.nav-link :href="route('initiatives.index')" :active="request()->routeIs('initiatives.*')">
                المبادرات
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManageExpenses->value)
            <x-layout.nav-link :href="route('expenses.index')" :active="request()->routeIs('expenses.*')">
                المصاريف
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManagePayroll->value)
            <x-layout.nav-link :href="route('workers.index')" :active="request()->routeIs('workers.*')">
                العمال
            </x-layout.nav-link>
            <x-layout.nav-link :href="route('payroll.draft')" :active="request()->routeIs('payroll.*')">
                الرواتب
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::RecordAttendance->value)
            <x-layout.nav-link :href="route('attendance')" :active="request()->routeIs('attendance')">
                الحضور
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ViewReports->value)
            <x-layout.nav-link :href="route('reports.sales')" :active="request()->routeIs('reports.*')">
                التقارير
            </x-layout.nav-link>
        @endcan

        @can('viewAny', \App\Models\Invoice::class)
            <x-layout.nav-link :href="route('invoices.index')" :active="request()->routeIs('invoices.*')">
                الفواتير
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ConfirmTransfers->value)
            {{-- How many wait for someone to check the bank: seen at a glance, not remembered. --}}
            <x-layout.nav-link :href="route('transfers.pending')" :active="request()->routeIs('transfers.*')">
                <span class="flex-1">تحويلات بانتظار التأكيد</span>
                <livewire:transfers.waiting-count />
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManageShifts->value)
            <x-layout.nav-link :href="route('shift')" :active="request()->routeIs('shift')">
                الوردية
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManageCustomers->value)
            <x-layout.nav-link :href="route('customers.index')" :active="request()->routeIs('customers.*')">
                العملاء
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ManagePrices->value)
            <x-layout.nav-link :href="route('prices.index')" :active="request()->routeIs('prices.*')">
                الأسعار
            </x-layout.nav-link>
        @endcan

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

        @can(\App\Enums\Permission::ManageSettings->value)
            <x-layout.nav-link :href="route('settings.index')" :active="request()->routeIs('settings.*')">
                الإعدادات
            </x-layout.nav-link>
        @endcan

        @can(\App\Enums\Permission::ViewActivityLog->value)
            <x-layout.nav-link :href="route('activity.index')" :active="request()->routeIs('activity.*')">
                سجل النشاطات
            </x-layout.nav-link>
        @endcan
    </nav>

    {{-- Account, for screens where the header has no room for it (below lg). --}}
    @auth
        <div class="flex flex-col gap-1 border-t border-line p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:hidden">
            <p class="truncate px-3 pb-1 text-sm text-ink-muted">
                مسجّل باسم <span class="font-medium text-ink">{{ auth()->user()->name }}</span>
            </p>

            <x-layout.nav-link :href="route('password.edit')" :active="request()->routeIs('password.edit')">
                تغيير كلمة المرور
            </x-layout.nav-link>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button
                    type="submit"
                    class="flex w-full items-center gap-3 rounded-md px-3 py-2.5 font-medium text-danger-ink transition-colors hover:bg-danger-soft"
                >
                    خروج
                </button>
            </form>
        </div>
    @endauth
</aside>
