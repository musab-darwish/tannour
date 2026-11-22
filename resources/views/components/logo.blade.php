@props([
    // "color" for the interface; "mono" in the current text color (print, single-color places).
    'tone' => 'color',
])

{{--
    The mark of تنّور: a balance whose pivot is a loaf. Bread sold by
    weight, and honestly. The name is written beside it in the heading
    font, so the mark itself carries no text. Decorative: the name next to
    it is what is read.
--}}
<svg viewBox="0 0 64 64" aria-hidden="true" focusable="false" {{ $attributes->class(['shrink-0']) }}>
    @if ($tone === 'mono')
        <g fill="currentColor">
            <rect x="30" y="24" width="4" height="28" rx="2" />
            <rect x="20" y="51" width="24" height="5" rx="2.5" />
            <rect x="7" y="22" width="50" height="3.5" rx="1.75" />
            <path d="M4 36h16a8 5 0 0 1-16 0zM44 36h16a8 5 0 0 1-16 0z" />
        </g>
        <ellipse cx="32" cy="15" rx="11" ry="7.5" fill="none" stroke="currentColor" stroke-width="2.5" />
        <path d="M12 25 6 36M12 25l6 11M52 25l-6 11M52 25l6 11" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
    @else
        <g class="fill-crust">
            <rect x="30" y="24" width="4" height="28" rx="2" />
            <rect x="20" y="51" width="24" height="5" rx="2.5" />
            <rect x="7" y="22" width="50" height="3.5" rx="1.75" />
            <path d="M4 36h16a8 5 0 0 1-16 0zM44 36h16a8 5 0 0 1-16 0z" />
        </g>
        <ellipse cx="32" cy="15" rx="11" ry="7.5" class="fill-wheat" />
        <path d="M26 14q3-2.2 6 0M32 14q3-2.2 6 0" class="stroke-crust" stroke-width="1.6" fill="none" stroke-linecap="round" />
        <path d="M12 25 6 36M12 25l6 11M52 25l-6 11M52 25l6 11" class="stroke-crust" stroke-width="2" stroke-linecap="round" />
    @endif
</svg>
