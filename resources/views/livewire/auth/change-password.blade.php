<form wire:submit="save" class="mx-auto flex max-w-md flex-col gap-6" novalidate>
    @if ($forced)
        <p role="alert" class="rounded-md bg-warning-soft px-4 py-3 font-medium text-warning-ink">
            كلمة مرورك الحالية وضعها لك شخص آخر. اختر كلمة مرور لا يعرفها أحد غيرك لتكمل.
        </p>
    @endif

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-5">
        <x-form.input
            name="current_password"
            label="كلمة المرور الحالية"
            type="password"
            autocomplete="current-password"
            ltr
        />

        <x-form.input
            name="password"
            label="كلمة المرور الجديدة"
            type="password"
            autocomplete="new-password"
            hint="8 خانات على الأقل، فيها حروف وأرقام."
            ltr
        />

        <x-form.input
            name="password_confirmation"
            label="تأكيد كلمة المرور الجديدة"
            type="password"
            autocomplete="new-password"
            ltr
        />

        <p class="text-sm text-ink-muted">بعد الحفظ تُغلق جلساتك المفتوحة على أي جهاز آخر.</p>
    </section>

    <div class="flex flex-wrap gap-3">
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ كلمة المرور</x-button>
    </div>
</form>
