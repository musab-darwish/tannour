@props([
    'href',
    'active' => false,
])

{{--
    The active item carries the view-transition name `nav-active`: when the
    page changes, the browser slides the highlight from the old item to the
    new one (see the view-transition rules in app.css).
--}}
<a
    href="{{ $href }}"
    wire:navigate
    @if ($active)
        aria-current="page"
        wire:transition.navigate="nav-active"
    @endif
    {{ $attributes->class([
        'flex items-center gap-3 rounded-md px-3 py-2.5 font-medium transition-colors duration-150',
        'bg-crust text-white' => $active,
        'text-ink hover:bg-wheat-soft' => ! $active,
    ]) }}
>
    {{ $slot }}
</a>
