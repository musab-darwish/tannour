@props(['current', 'from', 'to'])

{{--
    The reports, one tab each. Moving to another report keeps the period.
    A new report is one more line in $reports. `current` names the report
    shown: a Livewire update runs on Livewire's own route, not the page's.
    A report that needs more than seeing reports is listed only to whoever
    holds it (the cost of a kilo: seeing profits).
--}}
@php
    $reports = [
        'reports.sales' => 'المبيعات',
        'reports.production' => 'الإنتاج والهدر',
        'reports.shifts' => 'الورديات',
        'reports.debts' => 'الديون',
        'reports.stock' => 'المخزون',
        'reports.workers' => 'العمال',
    ];

    if (auth()->user()?->can(App\Enums\Permission::ViewProfit->value)) {
        $reports['reports.cost'] = 'التكلفة والربح';
    }
@endphp

<nav aria-label="التقارير" class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1">
    @foreach ($reports as $route => $label)
        <a
            href="{{ route($route, ['from' => $from, 'to' => $to]) }}"
            wire:navigate
            @if ($current === $route) aria-current="page" @endif
            @class([
                'shrink-0 rounded-md px-4 py-2 text-sm font-medium transition-colors',
                'bg-crust text-white' => $current === $route,
                'border border-line bg-surface text-ink hover:bg-wheat-soft' => $current !== $route,
            ])
        >{{ $label }}</a>
    @endforeach
</nav>
