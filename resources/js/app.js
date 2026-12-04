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

/** Arabic and Persian digits, and the Arabic decimal mark, as the keyboard may send them. */
const DIGIT_KEYS = {
    '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4', '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
    '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4', '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
    '٫': '.',
};

document.addEventListener('alpine:init', () => {
    /**
     * Keyboard use of the sale counter (livewire/sales/counter.blade.php), for
     * a cashier at a computer:
     *  - typing a digit anywhere starts a new weight in the "وزن آخر" field;
     *  - Enter saves (from the weight field the form submits by itself);
     *  - Escape withdraws the "unusual weight" question.
     *
     * While that question is open, Enter does nothing: the cashier must look
     * and choose, not press Enter twice out of habit.
     */
    window.Alpine.data('saleKeys', () => ({
        onKey(event) {
            if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing || event.target.closest('dialog')) {
                return;
            }

            const asking = this.$wire.confirmingWeight;

            if (event.key === 'Escape') {
                if (asking) {
                    this.$wire.cancelWeight();
                }

                return;
            }

            // A choice just made (kind of sale, way to pay) does not stop the weight from being typed.
            if (event.target.closest('input:not([type=radio]), select, textarea, [contenteditable]')) {
                return;
            }

            const key = DIGIT_KEYS[event.key] ?? event.key;

            if (/^[0-9.]$/.test(key)) {
                event.preventDefault();

                const field = this.$refs.quantity;
                field.focus();
                field.value = key;
                field.dispatchEvent(new Event('input', { bubbles: true }));

                return;
            }

            // Enter on another button (pay method, a note, "نعم") keeps its own meaning.
            if (event.key === 'Enter' && !asking && !event.target.closest('button:not([data-weight])')) {
                event.preventDefault();
                this.$el.requestSubmit();
            }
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

    /*
     * A page left open past its session (419): Livewire's own question is
     * in English. Ask in Arabic instead, once, however many requests fail.
     * Nothing was saved, so reloading loses nothing that the server had.
     */
    let pageExpired = false;

    window.Livewire.interceptRequest(({ onError }) => {
        onError(({ response, preventDefault }) => {
            if (response.status !== 419) {
                return;
            }

            preventDefault();

            if (pageExpired) {
                return;
            }

            pageExpired = true;

            if (window.confirm('انتهت صلاحية الصفحة لأنها بقيت مفتوحة طويلاً، ولم يُحفظ آخر ما أرسلته.\nهل تريد تحديث الصفحة الآن؟')) {
                window.location.reload();
            }
        });
    });
});
