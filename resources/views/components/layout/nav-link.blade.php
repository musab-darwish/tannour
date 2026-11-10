@props([
    'href',
    'active' => false,
])

<a
    href="{{ $href }}"
    @if ($active) aria-current="page" @endif
    {{ $attributes->class([
        'flex items-center gap-3 rounded-md px-3 py-2.5 font-medium transition-colors',
        'bg-crust text-white' => $active,
        'text-ink hover:bg-wheat-soft' => ! $active,
    ]) }}
>
    {{ $slot }}
</a>
