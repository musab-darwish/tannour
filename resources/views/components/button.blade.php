@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
])

@php
    $variantClasses = match ($variant) {
        'secondary' => 'border border-line bg-surface text-ink hover:bg-wheat-soft',
        // Quiet buttons whose label carries the status color (e.g. "إيقاف" / "تفعيل" in a list).
        'outline-danger' => 'border border-line bg-surface text-danger-ink hover:bg-danger-soft',
        'outline-success' => 'border border-line bg-surface text-success-ink hover:bg-success-soft',
        'danger' => 'bg-danger text-white hover:bg-danger-ink',
        'ghost' => 'text-ink hover:bg-wheat-soft',
        default => 'bg-crust text-white hover:bg-crust-hover',
    };

    $sizeClasses = match ($size) {
        'sm' => 'px-3 py-2 text-sm',
        'lg' => 'px-6 py-4 text-lg',
        default => 'px-5 py-3',
    };
@endphp

{{--
    While Livewire runs this button's action — or submits the form it sits
    in — it gets a [data-loading] attribute (on itself or on the form).
    The label then fades out and a spinner takes its place, at the same
    size, so the layout does not jump.
--}}
<button
    type="{{ $type }}"
    {{ $attributes->class([
        'relative inline-flex items-center justify-center rounded-md font-medium transition-[background-color,color,opacity,transform] duration-150 active:scale-[0.98]',
        'disabled:cursor-not-allowed disabled:opacity-50 disabled:active:scale-100',
        'data-loading:pointer-events-none in-data-loading:pointer-events-none',
        $variantClasses,
        $sizeClasses,
    ]) }}
>
    <span class="inline-flex items-center gap-2 transition-opacity duration-150 in-data-loading:opacity-0">
        {{ $slot }}
    </span>

    <span class="absolute inset-0 hidden items-center justify-center in-data-loading:flex" aria-hidden="true">
        <svg class="size-5 animate-spin" viewBox="0 0 24 24" fill="none">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity="0.25" stroke-width="3" />
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
        </svg>
    </span>
</button>
