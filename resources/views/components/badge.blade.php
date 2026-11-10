@props([
    'tone' => 'neutral',
])

@php
    // Status colors keep one meaning across the whole system.
    $toneClasses = match ($tone) {
        'success' => 'bg-success-soft text-success-ink',
        'warning' => 'bg-warning-soft text-warning-ink',
        'danger' => 'bg-danger-soft text-danger-ink',
        default => 'bg-wheat-soft text-ink',
    };
@endphp

<span {{ $attributes->class(['inline-flex items-center rounded-sm px-2.5 py-1 text-sm font-medium', $toneClasses]) }}>
    {{ $slot }}
</span>
