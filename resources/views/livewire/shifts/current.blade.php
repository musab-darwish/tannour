<div class="mx-auto flex max-w-xl flex-col gap-6">
    @if ($shift)
        <section wire:key="shift-{{ $shift->id }}" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold">وردية #{{ $shift->id }}</h2>
                <x-badge :tone="$shift->isLeftOver() ? 'danger' : 'success'">مفتوحة</x-badge>
            </div>

            {{-- A shift from an earlier day was never closed: a power cut, or forgotten. --}}
            @if ($shift->isLeftOver())
                <div role="alert" class="rounded-md bg-danger-soft px-3 py-2.5 text-sm text-danger-ink">
                    <p class="font-medium">هذه الوردية مفتوحة منذ {{ $shift->opened_at->translatedFormat('l j F') }} ولم تُغلق.</p>
                    <p class="mt-1">ربما انقطعت الكهرباء أو نُسي إغلاقها. تُغلق بعدّ النقد الموجود قبل أي بيع نقدي جديد.</p>
                </div>
            @endif

            <dl class="grid grid-cols-2 gap-4">
                <div class="flex flex-col gap-1">
                    <dt class="text-sm text-ink-muted">فُتحت</dt>
                    <dd class="font-medium tabular-nums">{{ $shift->opened_at->translatedFormat('j F، H:i') }}</dd>
                    <dd class="text-sm text-ink-muted">{{ $shift->opened_at->gt(now()->subMinute()) ? 'الآن' : $shift->opened_at->diffForHumans() }}</dd>
                </div>
                <div class="flex flex-col gap-1">
                    <dt class="text-sm text-ink-muted">النقد عند البدء</dt>
                    <dd class="text-2xl font-bold"><x-money :amount="$shift->opening_cash" /></dd>
                </div>
            </dl>
        </section>
    @else
        <form wire:submit="open" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <div>
                <h2 class="text-lg font-bold">لا توجد وردية مفتوحة</h2>
                <p class="mt-1 text-ink-muted">افتح وردية قبل البيع النقدي. كل نقد يدخل الدرج أو يخرج منه يُحسب عليها حتى إغلاقها.</p>
            </div>

            <x-form.input
                name="openingCash"
                label="النقد في الدرج الآن (شيكل)"
                hint="عُدّ النقد الموجود في الدرج قبل البدء، واكتب صفراً إن كان فارغاً."
                inputmode="decimal"
                autocomplete="off"
                placeholder="0.00"
                autofocus
                ltr
            />

            <x-form.actions>
                <x-button type="submit" size="lg" wire:loading.attr="disabled" wire:target="open">فتح الوردية</x-button>
            </x-form.actions>
        </form>
    @endif
</div>
