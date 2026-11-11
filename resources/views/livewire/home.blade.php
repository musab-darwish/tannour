<div class="mx-auto flex max-w-5xl flex-col gap-6">
    <p class="text-ink-muted">
        صفحة مؤقتة تعرض هوية «{{ config('app.name') }}» كما ستظهر في كل الشاشات: الألوان، والخطوط، والأزرار، وألوان الحالات.
    </p>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">الألوان</h2>

        <ul class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
            @foreach ($palette as $color)
                <li class="overflow-hidden rounded-md border border-line">
                    <div class="h-14 {{ $color['swatch'] }}"></div>
                    <div class="p-3">
                        <p class="font-medium">{{ $color['usage'] }}</p>
                        <p class="text-sm text-ink-muted" dir="ltr">{{ $color['token'] }} · {{ $color['hex'] }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">الخطوط</h2>

        <div class="mt-4 grid gap-6 sm:grid-cols-2">
            <div>
                <p class="text-sm text-ink-muted">العناوين — ثمانية (عريض)</p>
                <p class="mt-1 font-display text-4xl font-bold">خبز بلدي بالوزن والأمانة</p>
            </div>
            <div>
                <p class="text-sm text-ink-muted">الواجهة والأرقام — ثمانية</p>
                <p class="mt-1 text-lg">فاتورة رقم 1024 بوزن 2.500 كغ</p>
                <p class="mt-1 text-3xl font-semibold"><x-money amount="17.50" /></p>
                <p class="mt-1 tracking-widest text-ink-muted tabular-nums">0123456789</p>
            </div>
        </div>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">الأزرار</h2>

        <div class="mt-4 flex flex-wrap gap-3">
            <x-button>حفظ وطباعة</x-button>
            <x-button variant="secondary">إلغاء</x-button>
            <x-button disabled>غير متاح</x-button>
        </div>

        <h3 class="mt-6 text-lg font-semibold">أزرار الوزن</h3>
        <p class="mt-1 text-sm text-ink-muted">
            اضغط وزناً: الاختيار يُحفظ في الخادم عبر Livewire. الوزن المختار الآن:
            <span class="font-semibold text-ink tabular-nums" data-test="selected-weight">{{ $selectedWeight }}</span> كغ.
        </p>

        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ($weights as $weight)
                <button
                    type="button"
                    wire:key="weight-{{ $weight }}"
                    wire:click="selectWeight('{{ $weight }}')"
                    aria-pressed="{{ $weight === $selectedWeight ? 'true' : 'false' }}"
                    @class([
                        'rounded-lg py-5 text-2xl font-semibold tabular-nums transition-colors',
                        'bg-crust text-white' => $weight === $selectedWeight,
                        'bg-wheat-soft text-ink hover:bg-wheat' => $weight !== $selectedWeight,
                    ])
                >
                    {{ $weight }} <span class="text-base font-medium">كغ</span>
                </button>
            @endforeach
        </div>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">الإشعارات والتأكيد</h2>
        <p class="mt-1 text-sm text-ink-muted">
            كل عملية تُنهي بإشعار يختفي وحده (مرّر الفأرة فوقه ليبقى). والعمليات التي يصعب التراجع عنها تسأل أولاً.
        </p>

        <div class="mt-4 flex flex-wrap gap-3">
            {{-- Sent by the server, after the action runs (shows the button's loading state too). --}}
            <x-button wire:click="saveDemo">حفظ (من الخادم)</x-button>

            {{-- Sent in the browser, without a request. --}}
            <x-button variant="secondary" x-on:click="$dispatch('toast', { message: 'تعذّر الاتصال بالطابعة.', type: 'error' })">خطأ</x-button>
            <x-button variant="secondary" x-on:click="$dispatch('toast', { message: 'تحويل بانتظار تأكيد المحاسب.', type: 'warning' })">تنبيه</x-button>
            <x-button variant="secondary" x-on:click="$dispatch('toast', { message: 'سعر الكيلو الجديد يبدأ غداً.', type: 'info' })">معلومة</x-button>

            <x-confirm
                title="إلغاء الفاتورة رقم 1024؟"
                message="تبقى الفاتورة في السجل بحالة «ملغاة» ولا يمكن التراجع عن الإلغاء."
                confirm-label="إلغاء الفاتورة"
                cancel-label="رجوع"
                wire:click="cancelDemo"
            >
                <x-slot:trigger>
                    <x-button variant="outline-danger">إلغاء فاتورة…</x-button>
                </x-slot:trigger>
            </x-confirm>
        </div>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">ألوان الحالات</h2>
        <p class="mt-1 text-sm text-ink-muted">كل لون يحمل المعنى نفسه في كل النظام.</p>

        <div class="mt-4 flex flex-wrap gap-2">
            <x-badge tone="success">مدفوعة</x-badge>
            <x-badge tone="success">مؤكَّد</x-badge>
            <x-badge tone="warning">بانتظار التأكيد</x-badge>
            <x-badge tone="warning">مدفوعة جزئياً</x-badge>
            <x-badge tone="danger">متأخرة</x-badge>
            <x-badge tone="danger">ملغاة</x-badge>
            <x-badge>جديد</x-badge>
        </div>
    </section>
</div>
