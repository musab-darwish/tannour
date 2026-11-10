@props([
    'title',
    'message' => null,
    'confirmLabel' => 'تأكيد',
    'cancelLabel' => 'إلغاء',
    'tone' => 'danger',
])

{{--
    Asks before an action that is hard to undo.

    Usage — the `wire:click` (or any attribute) goes on the confirm button:
        <x-confirm title="…" message="…" confirm-label="إيقاف" wire:click="deactivate(5)">
            <x-slot:trigger>
                <x-button variant="secondary">إيقاف</x-button>
            </x-slot:trigger>
        </x-confirm>

    Built on the native <dialog>: focus moves into it and back, Escape and a
    click outside close it, and the rest of the page cannot be reached while
    it is open. The safe choice (cancel) has the initial focus.
--}}
<div x-data x-id="['confirm-title', 'confirm-message']" class="contents">
    <span x-on:click="$refs.dialog.showModal()" class="contents">
        {{ $trigger }}
    </span>

    <dialog
        x-ref="dialog"
        x-bind:aria-labelledby="$id('confirm-title')"
        @if ($message) x-bind:aria-describedby="$id('confirm-message')" @endif
        x-on:click="if ($event.target === $el) $el.close()"
        class="dialog p-0 text-start"
    >
        <div class="flex flex-col gap-5 p-6">
            <div class="flex items-start gap-4">
                <span
                    @class([
                        'flex size-10 shrink-0 items-center justify-center rounded-full',
                        'bg-danger-soft text-danger' => $tone === 'danger',
                        'bg-wheat-soft text-crust' => $tone !== 'danger',
                    ])
                    aria-hidden="true"
                >
                    <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M10 2.5l8 14.5H2z" />
                        <path d="M10 8v4M10 14.5v.01" />
                    </svg>
                </span>

                <div class="flex flex-col gap-1.5">
                    <h2 x-bind:id="$id('confirm-title')" class="text-xl font-bold">{{ $title }}</h2>

                    @if ($message)
                        <p x-bind:id="$id('confirm-message')" class="leading-relaxed text-ink-muted">{{ $message }}</p>
                    @endif
                </div>
            </div>

            {{-- On phones the buttons stack full width, the action on top and "cancel" under it. --}}
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end max-sm:*:w-full">
                <x-button variant="secondary" x-on:click="$refs.dialog.close()" autofocus>
                    {{ $cancelLabel }}
                </x-button>

                <x-button
                    :variant="$tone === 'danger' ? 'danger' : 'primary'"
                    x-on:click="$refs.dialog.close()"
                    {{ $attributes }}
                >
                    {{ $confirmLabel }}
                </x-button>
            </div>
        </div>
    </dialog>
</div>
