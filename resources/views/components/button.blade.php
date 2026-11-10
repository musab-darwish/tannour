@props([
    'variant' => 'primary',
    'type' => 'button',
])

@php
    $variantClasses = match ($variant) {
        'secondary' => 'border border-line bg-surface text-ink hover:bg-wheat-soft',
        default => 'bg-crust text-white hover:bg-crust-hover',
    };
@endphp

<button
    type="{{ $type }}"
    {{ $attributes->class([
        'inline-flex items-center justify-center gap-2 rounded-md px-5 py-3 font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50',
        $variantClasses,
    ]) }}
>
    {{ $slot }}
</button>
