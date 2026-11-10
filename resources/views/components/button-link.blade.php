@props([
    'href',
    'variant' => 'primary',
    'size' => 'md',
])

@php
    $variantClasses = match ($variant) {
        'secondary' => 'border border-line bg-surface text-ink hover:bg-wheat-soft',
        default => 'bg-crust text-white hover:bg-crust-hover',
    };

    $sizeClasses = match ($size) {
        'sm' => 'px-3 py-2 text-sm',
        default => 'px-5 py-3',
    };
@endphp

{{--
    A link that looks like a button. Moving to another screen is a link,
    not a button: it can be opened in a new tab and read by screen readers
    as navigation. `wire:navigate` swaps the page without a full reload.
--}}
<a
    href="{{ $href }}"
    wire:navigate
    {{ $attributes->class([
        'inline-flex items-center justify-center gap-2 rounded-md font-medium transition-[background-color,color,transform] duration-150 active:scale-[0.98]',
        $variantClasses,
        $sizeClasses,
    ]) }}
>
    {{ $slot }}
</a>
