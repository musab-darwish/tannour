@props([
    'name',
    'label',
    'type' => 'text',
    'hint' => null,
    'ltr' => false,
    // Send each change to the server at once (filters), instead of on submit.
    'live' => false,
    // Send the value when the field is left (to check it while the form is still open).
    // Livewire 4: `.blur` alone only updates the browser copy; `.live.blur` reaches the server.
    'blur' => false,
    // Smaller field, for filter bars.
    'compact' => false,
])

@php
    // `form.phone` -> error key `form.phone`, element id `form-phone`.
    $id = str_replace('.', '-', $name);
    $hasError = $errors->has($name);
    $describedBy = $hasError ? "{$id}-error" : ($hint ? "{$id}-hint" : null);
@endphp

<div class="flex flex-col gap-2">
    <label for="{{ $id }}" @class(['font-medium', 'text-sm' => $compact])>{{ $label }}</label>

    <input
        id="{{ $id }}"
        type="{{ $type }}"
        @if ($live) wire:model.live="{{ $name }}" @elseif ($blur) wire:model.live.blur="{{ $name }}" @else wire:model="{{ $name }}" @endif
        @if ($ltr) dir="ltr" @endif
        @if ($hasError) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes->class([
            'rounded-md border bg-surface transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50',
            'px-4 py-3' => ! $compact,
            'px-3 py-2.5' => $compact,
            // A soft ring replaces the outline on focus: visible, but calmer inside forms.
            'focus:ring-3 focus:outline-none focus-visible:outline-none',
            'text-end tabular-nums' => $ltr,
            'disabled:cursor-not-allowed disabled:bg-dough disabled:text-ink-muted',
            'border-danger focus:ring-danger/20' => $hasError,
            'border-line hover:border-ink-muted/40 focus:border-crust focus:ring-crust/20' => ! $hasError,
        ]) }}
    >

    @if ($hasError)
        <p id="{{ $id }}-error" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $errors->first($name) }}</p>
    @elseif ($hint)
        <p id="{{ $id }}-hint" class="text-sm text-ink-muted">{{ $hint }}</p>
    @endif
</div>
