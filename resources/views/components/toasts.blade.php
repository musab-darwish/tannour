{{--
    Toast notifications, shared by every layout.

    Toasts flashed before a redirect (App\Support\Toast::flash) are handed to
    the region as JSON. The JSON_HEX_* flags write <, >, & and quotes as
    <… escapes, so a message that contains user input (a name, say)
    cannot close the script tag; Arabic stays readable (UNESCAPED_UNICODE).
    The region then shows the text with `x-text`, never as HTML.

    `@persist` keeps the region alive across `wire:navigate` page changes, so a
    toast that is showing is not cut off when the user moves to another page.
--}}
@php($pending = \App\Support\Toast::pending())

@if ($pending)
    <script type="application/json" id="flashed-toasts">@json($pending, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
@endif

@persist('toasts')
    <div
        x-data="toasts"
        x-on:toast.window="add($event.detail)"
        x-on:livewire:navigated.window="readFlashed()"
        role="region"
        aria-label="الإشعارات"
        class="pointer-events-none fixed inset-x-4 top-4 z-50 flex flex-col gap-2 sm:inset-x-auto sm:end-4 sm:w-96"
    >
        <template x-for="toast in items" :key="toast.id">
            <div
                x-show="toast.visible"
                x-transition:leave="transition duration-200 ease-in"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0 -translate-y-2"
                x-on:mouseenter="pause(toast)"
                x-on:mouseleave="resume(toast)"
                x-on:focusin="pause(toast)"
                x-on:focusout="resume(toast)"
                x-bind:role="toast.type === 'error' ? 'alert' : 'status'"
                x-bind:class="{
                    'border-s-success': toast.type === 'success',
                    'border-s-danger': toast.type === 'error',
                    'border-s-warning': toast.type === 'warning',
                    'border-s-crust': toast.type === 'info',
                }"
                class="group pointer-events-auto relative flex animate-toast-in items-start gap-3 overflow-hidden rounded-lg border border-s-4 border-line bg-surface p-4 shadow-lg shadow-ink/10"
            >
                {{-- Icon: color carries the meaning, the shape repeats it for those who can't rely on color. --}}
                <span
                    class="mt-0.5 shrink-0"
                    x-bind:class="{
                        'text-success': toast.type === 'success',
                        'text-danger': toast.type === 'error',
                        'text-warning': toast.type === 'warning',
                        'text-crust': toast.type === 'info',
                    }"
                    aria-hidden="true"
                >
                    <template x-if="toast.type === 'success'">
                        <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="10" cy="10" r="8" />
                            <path d="M6.5 10.5l2.3 2.2 4.7-5" />
                        </svg>
                    </template>
                    <template x-if="toast.type === 'error'">
                        <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <circle cx="10" cy="10" r="8" />
                            <path d="M7.5 7.5l5 5M12.5 7.5l-5 5" />
                        </svg>
                    </template>
                    <template x-if="toast.type === 'warning'">
                        <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10 2.5l8 14.5H2z" />
                            <path d="M10 8v4M10 14.5v.01" />
                        </svg>
                    </template>
                    <template x-if="toast.type === 'info'">
                        <svg class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <circle cx="10" cy="10" r="8" />
                            <path d="M10 9v5M10 6v.01" />
                        </svg>
                    </template>
                </span>

                <p class="flex-1 font-medium leading-relaxed" x-text="toast.message"></p>

                <button
                    type="button"
                    x-on:click="dismiss(toast.id)"
                    class="-m-1 shrink-0 rounded-sm p-1 text-ink-muted transition-colors hover:bg-wheat-soft hover:text-ink"
                    aria-label="إغلاق الإشعار"
                >
                    <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M5 5l10 10M15 5L5 15" />
                    </svg>
                </button>

                {{-- Time left before it closes. Pauses with the countdown on hover. --}}
                <span
                    class="absolute inset-x-0 bottom-0 h-0.5 origin-left animate-toast-timer group-hover:[animation-play-state:paused] group-focus-within:[animation-play-state:paused] motion-reduce:hidden"
                    x-bind:class="{
                        'bg-success/50': toast.type === 'success',
                        'bg-danger/50': toast.type === 'error',
                        'bg-warning/50': toast.type === 'warning',
                        'bg-crust/40': toast.type === 'info',
                    }"
                    x-bind:style="`animation-duration: ${toast.duration}ms`"
                    aria-hidden="true"
                ></span>
            </div>
        </template>
    </div>
@endpersist
