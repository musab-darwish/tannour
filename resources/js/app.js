/*
 * Tannour front-end behaviour.
 *
 * Livewire ships Alpine, so there is no separate import: we hook into the
 * events Livewire and Alpine fire while starting. This module is loaded
 * with `type="module"`, which runs before the page's DOMContentLoaded —
 * early enough for both listeners below.
 */

/** How long each kind of toast stays on screen, in milliseconds. */
const TOAST_DURATIONS = {
    success: 4000,
    info: 4000,
    warning: 6000,
    error: 7000,
};

/** Older toasts are dropped beyond this many, so the stack never covers the screen. */
const MAX_TOASTS = 4;

document.addEventListener('alpine:init', () => {
    /**
     * The toast region (components/toasts.blade.php).
     *
     * Toasts arrive two ways:
     *  - `toast` browser events, dispatched by Livewire components or by Alpine
     *    (`$dispatch('toast', { message, type })`) for the page the user is on;
     *  - a JSON block the server writes into the page for toasts flashed before
     *    a redirect. It is read once and removed, so going "back" to a cached
     *    page does not show the same toast again.
     */
    window.Alpine.data('toasts', () => ({
        items: [],
        nextId: 1,

        init() {
            this.readFlashed();
        },

        readFlashed() {
            const source = document.getElementById('flashed-toasts');

            if (!source) {
                return;
            }

            source.remove();
            JSON.parse(source.textContent).forEach((toast) => this.add(toast));
        },

        add({ message, type = 'success' }) {
            if (!message) {
                return;
            }

            const duration = TOAST_DURATIONS[type] ?? TOAST_DURATIONS.info;

            this.items.push({
                id: this.nextId++,
                message,
                type,
                duration,
                remaining: duration,
                startedAt: 0,
                timer: null,
                paused: false,
                visible: true,
            });

            const toast = this.items[this.items.length - 1];
            this.resume(toast);

            const shown = this.items.filter((item) => item.visible);
            if (shown.length > MAX_TOASTS) {
                this.dismiss(shown[0].id);
            }
        },

        /** Hovering a toast (or focusing it) stops its countdown. */
        pause(toast) {
            // Hover and focus can both pause; count the elapsed time only once.
            if (toast.paused) {
                return;
            }

            toast.paused = true;
            clearTimeout(toast.timer);
            toast.remaining -= Date.now() - toast.startedAt;
        },

        resume(toast) {
            if (toast.timer && !toast.paused) {
                return;
            }

            toast.paused = false;
            toast.startedAt = Date.now();
            toast.timer = setTimeout(() => this.dismiss(toast.id), Math.max(toast.remaining, 1000));
        },

        dismiss(id) {
            const toast = this.items.find((item) => item.id === id);

            if (!toast || !toast.visible) {
                return;
            }

            clearTimeout(toast.timer);
            toast.visible = false;

            // Remove it once the leave transition has played.
            setTimeout(() => {
                this.items = this.items.filter((item) => item.id !== id);
            }, 300);
        },
    }));
});

document.addEventListener('livewire:init', () => {
    /*
     * After a request that leaves a form with errors, move the keyboard focus
     * to the first invalid field so the user sees what to fix — important on
     * long forms where the error may be off screen.
     */
    window.Livewire.hook('commit', ({ component, succeed }) => {
        succeed(() => {
            queueMicrotask(() => {
                const invalid = component.el.querySelector('[aria-invalid="true"]');

                if (!invalid || invalid.contains(document.activeElement)) {
                    return;
                }

                invalid.focus({ preventScroll: true });
                invalid.scrollIntoView({ block: 'center', behavior: 'smooth' });
            });
        });
    });
});
