@props([
    'name',
    'label',
    'type' => 'text',
    'hint' => null,
    'ltr' => false,
])

@php
    // `form.phone` -> error key `form.phone`, element id `form-phone`.
    $id = str_replace('.', '-', $name);
    $hasError = $errors->has($name);
@endphp

<div class="flex flex-col gap-2">
    <label for="{{ $id }}" class="font-medium">{{ $label }}</label>

    <input
        id="{{ $id }}"
        type="{{ $type }}"
        wire:model="{{ $name }}"
        @if ($ltr) dir="ltr" @endif
        @if ($hasError) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
        {{ $attributes->class([
            'rounded-md border bg-surface px-4 py-3 placeholder:text-ink-muted/50',
            'text-end tabular-nums' => $ltr,
            'border-danger' => $hasError,
            'border-line' => ! $hasError,
        ]) }}
    >

    @if ($hasError)
        <p id="{{ $id }}-error" class="text-sm font-medium text-danger-ink">{{ $errors->first($name) }}</p>
    @elseif ($hint)
        <p class="text-sm text-ink-muted">{{ $hint }}</p>
    @endif
</div>
