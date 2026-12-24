@props([
    'series',
    'points',
    'label',
])

{{--
    A few series as lines over the same points, oldest at the start (the
    right, in Arabic), on one value axis.

    series: [['name' => 'تكلفة الكيلو', 'tone' => 'crust'|'wheat', 'values' => ['5.10', null, ...]], ...]
    points: [['axis' => 'نوفمبر', 'readout' => ['label' => 'نوفمبر 2026',
             'values' => ['5.10 ₪', '5.60 ₪'] (one per series, '—' for none), 'note' => '...']], ...]

    Only the lines are SVG, stretched to the box with a stroke that keeps
    its width; dots and text are HTML so they never stretch. Pointing at a
    point's column shows its figures above the chart, the series' names
    beside their colour (so the readout is the legend too); the last
    point's show by default. A missing value breaks the line.
--}}
@php
    use App\Support\ChartScale;

    $scale = ChartScale::for(array_merge(...array_column($series, 'values')));
    $count = count($points);
    $default = $points[array_key_last($points)]['readout'];
    $colours = ['crust' => 'var(--color-crust)', 'wheat' => 'var(--color-wheat)'];
    $swatches = ['crust' => 'bg-crust', 'wheat' => 'bg-wheat'];

    // Positions as percents of the box. The page is right to left: the
    // first point sits at the right, in the middle of its column.
    $x = fn (int $index): string => bcsub('100', bcdiv(bcmul(bcadd((string) $index, '0.5', 1), '100', 4), (string) $count, 4), 2);
    $y = fn (string $value): string => bcsub('100', $scale->percent($value), 2);

    $lines = array_map(function (array $one) use ($x, $y): array {
        $segments = [[]];

        foreach ($one['values'] as $index => $value) {
            if ($value === null) {
                $segments[] = [];

                continue;
            }

            $segments[array_key_last($segments)][] = $x($index).','.$y($value);
        }

        return array_values(array_filter($segments, fn (array $segment): bool => count($segment) > 1));
    }, $series);
@endphp

<figure {{ $attributes->class(['flex flex-col gap-3']) }} x-data="{ shown: @js($default) }">
    <div class="flex min-h-6 flex-wrap items-center gap-x-4 gap-y-1" aria-hidden="true">
        <span class="text-sm text-ink-muted" x-text="shown.label">{{ $default['label'] }}</span>
        @foreach ($series as $index => $one)
            <span class="flex items-center gap-1.5">
                <span class="h-0.5 w-4 rounded-full {{ $swatches[$one['tone']] }}"></span>
                <span class="font-bold" x-text="shown.values[{{ $index }}]">{{ $default['values'][$index] }}</span>
                <span class="text-sm text-ink-muted">{{ $one['name'] }}</span>
            </span>
        @endforeach
        <span class="text-sm" x-text="shown.note">{{ $default['note'] }}</span>
    </div>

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

            <div class="absolute inset-0 flex" x-on:mouseleave="shown = @js($default)">
                @foreach ($points as $point)
                    <div class="group relative h-full flex-1" x-on:mouseenter="shown = @js($point['readout'])">
                        <div class="absolute inset-y-0 start-1/2 w-px bg-line opacity-0 transition-opacity group-hover:opacity-100"></div>
                    </div>
                @endforeach
            </div>

            <svg class="pointer-events-none absolute inset-0 size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                @foreach ($lines as $index => $segments)
                    @foreach ($segments as $segment)
                        <polyline
                            points="{{ implode(' ', $segment) }}"
                            fill="none"
                            stroke="{{ $colours[$series[$index]['tone']] }}"
                            stroke-width="2"
                            stroke-linejoin="round"
                            stroke-linecap="round"
                            vector-effect="non-scaling-stroke"
                        />
                    @endforeach
                @endforeach
            </svg>

            @foreach ($series as $one)
                @foreach ($one['values'] as $index => $value)
                    @if ($value !== null)
                        <span
                            class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-surface {{ $swatches[$one['tone']] }}"
                            style="left: {{ $x($index) }}%; top: {{ $y($value) }}%"
                        ></span>
                    @endif
                @endforeach
            @endforeach
        </div>
    </div>

    <div class="flex gap-2 text-xs text-ink-muted" aria-hidden="true">
        <div class="w-10 shrink-0"></div>
        <div class="flex flex-1">
            @foreach ($points as $point)
                <span class="flex-1 text-center">{{ $point['axis'] }}</span>
            @endforeach
        </div>
    </div>

    {{ $slot }}
</figure>
