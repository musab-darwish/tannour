@props([
    'bars',
    'label',
])

{{--
    One series as columns, oldest at the start (the right, in Arabic),
    drawn in HTML so it stays sharp at any width.

    Each bar: ['value' => '120.50', 'axis' => '23/12' or null,
    'readout' => ['value' => '120.50 ₪', 'label' => 'الثلاثاء 23 ديسمبر'],
    'muted' => true for a bar still in progress (today)].

    Pointing at a column (the whole height, not only the bar) shows its
    figures above the chart; the last bar's show by default. The figures
    are also in the table the caller puts below, for keyboards and
    screen readers.
--}}
@php
    use App\Support\ChartScale;

    $scale = ChartScale::for(array_column($bars, 'value'));
    $default = $bars[array_key_last($bars)]['readout'];
@endphp

<figure {{ $attributes->class(['flex flex-col gap-3']) }} x-data="{ shown: @js($default) }">
    <p class="flex min-h-6 flex-wrap items-baseline gap-x-2" aria-hidden="true">
        <span class="font-bold" x-text="shown.value">{{ $default['value'] }}</span>
        <span class="text-sm text-ink-muted" x-text="shown.label">{{ $default['label'] }}</span>
    </p>

    <div class="flex gap-2" role="img" aria-label="{{ $label }}">
        <div class="relative w-10 shrink-0 text-xs text-ink-muted tabular-nums" aria-hidden="true">
            @foreach ($scale->ticks as $tick)
                <span class="absolute end-0 translate-y-1/2" style="bottom: {{ $scale->percent($tick) }}%"><span dir="ltr">{{ ChartScale::label($tick) }}</span></span>
            @endforeach
        </div>

        <div class="relative h-44 flex-1 sm:h-52">
            @foreach ($scale->ticks as $tick)
                <div class="absolute inset-x-0 border-t border-line" style="bottom: {{ $scale->percent($tick) }}%"></div>
            @endforeach

            <div class="absolute inset-0 flex items-end gap-0.5" x-on:mouseleave="shown = @js($default)">
                @foreach ($bars as $bar)
                    <div
                        class="group flex h-full flex-1 items-end justify-center"
                        x-on:mouseenter="shown = @js($bar['readout'])"
                    >
                        <div
                            @class([
                                'w-full max-w-6 rounded-t-[4px] transition-colors',
                                'bg-crust group-hover:bg-crust-hover' => ! ($bar['muted'] ?? false),
                                'bg-wheat group-hover:bg-crust' => $bar['muted'] ?? false,
                            ])
                            style="height: {{ $scale->percent($bar['value']) }}%"
                        ></div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="flex gap-2 text-xs text-ink-muted" aria-hidden="true">
        <div class="w-10 shrink-0"></div>
        <div class="flex h-4 flex-1 gap-0.5">
            @foreach ($bars as $bar)
                <div class="relative flex-1">
                    @if ($bar['axis'] ?? null)
                        <span @class([
                            'absolute top-0 whitespace-nowrap',
                            'end-0' => $loop->last,
                            '-inset-x-4 text-center' => ! $loop->last,
                        ])><span dir="ltr">{{ $bar['axis'] }}</span></span>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    {{ $slot }}
</figure>
