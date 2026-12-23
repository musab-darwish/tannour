@props(['period', 'presets', 'printHref' => null])

{{--
    The period picker of every report: a ready period in one tap, or any two
    days. Works with the PicksReportPeriod trait (its `from`, `to` and
    `usePreset`). The ready period in use is marked; any other is "مخصص".
--}}
@php
    $current = $period->preset();
@endphp

<div class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4">
    <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap" role="group" aria-label="الفترة">
        @foreach ($presets as $key => $preset)
            <button
                type="button"
                wire:click="usePreset('{{ $key }}')"
                aria-pressed="{{ $current === $key ? 'true' : 'false' }}"
                @class([
                    'rounded-md border px-3 py-2 text-sm font-medium transition-[background-color,color,transform] duration-150 active:scale-[0.98]',
                    'border-crust bg-crust text-white' => $current === $key,
                    'border-line bg-surface text-ink hover:bg-wheat-soft' => $current !== $key,
                ])
            >{{ $preset['label'] }}</button>
        @endforeach
        <span @class([
            'flex items-center justify-center rounded-md border px-3 py-2 text-sm font-medium',
            'border-crust bg-crust text-white' => $current === null,
            'border-dashed border-line text-ink-muted' => $current !== null,
        ])>مخصص</span>
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
        <x-form.input name="from" label="من" type="date" live compact ltr />
        <x-form.input name="to" label="إلى" type="date" live compact ltr />

        @if ($printHref)
            <a href="{{ $printHref }}" target="_blank" rel="noopener" class="col-span-2 inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-3 py-2 text-sm font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98] sm:col-span-1">طباعة التقرير</a>
        @endif
    </div>

    <p class="text-sm text-ink-muted">
        {{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless.
        يوم العمل يبدأ الساعة <span dir="ltr">{{ \App\Support\WorkDay::startHour() }}:00</span>، فما قبلها يُحسب لليوم السابق.
    </p>
</div>
