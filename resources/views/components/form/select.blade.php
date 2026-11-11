@props([
    'name',
    'label',
    'hint' => null,
])

@php($id = str_replace('.', '-', $name))

{{-- A labelled <select>, styled like <x-form.input>. Options go in the slot. --}}
<div class="flex flex-col gap-2">
    <label for="{{ $id }}" class="text-sm font-medium">{{ $label }}</label>

    <select
        id="{{ $id }}"
        {{ $attributes->class('rounded-md border border-line bg-surface px-3 py-2.5 transition-[border-color,box-shadow] duration-150 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none focus-visible:outline-none') }}
    >
        {{ $slot }}
    </select>

    @error($name)
        <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
    @else
        @if ($hint)
            <p class="text-sm text-ink-muted">{{ $hint }}</p>
        @endif
    @enderror
</div>
