<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <section class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-2xl font-bold">{{ $initiative->name }}</h2>
        <p class="text-ink-muted">
            رصيد الخبز
            <span class="text-2xl font-bold text-ink"><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($balance) }}</span> كغ</span>
        </p>
    </section>

    <form wire:submit="save" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        @if ($initiative->distribution->isGiven())
            <div class="grid grid-cols-2 gap-2" role="group" aria-label="أين ذهب الخبز؟">
                <x-button :variant="$spoiled ? 'secondary' : 'primary'" wire:click="$set('spoiled', false)" aria-pressed="{{ $spoiled ? 'false' : 'true' }}">وُزّع مجاناً</x-button>
                <x-button :variant="$spoiled ? 'primary' : 'secondary'" wire:click="$set('spoiled', true)" aria-pressed="{{ $spoiled ? 'true' : 'false' }}">تلف أو بات</x-button>
            </div>
        @else
            <h2 class="text-lg font-bold">تسجيل خبز تلف أو بات</h2>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.input name="weight" label="الوزن (كغ)" inputmode="decimal" autocomplete="off" compact ltr />

            @if ($spoiled)
                <x-form.input name="reason" label="السبب" autocomplete="off" placeholder="مثلاً: بات ولم يُوزَّع" compact />
            @else
                <x-form.input name="organization" label="الجهة المستلمة" autocomplete="off" placeholder="مثلاً: لجنة المخيم" compact />
                <x-form.input name="location" label="المخيم أو مركز الإيواء" autocomplete="off" compact />
                <x-form.input name="receiver" label="اسم المستلم" autocomplete="off" compact />
            @endif
        </div>

        @if (! $spoiled && $photos)
            <div class="flex flex-col gap-2">
                <p class="text-sm font-medium">صورة التسليم أو التوقيع (اختياري)</p>
                <div class="flex flex-wrap items-center gap-3">
                    @if ($proof && ! $errors->has('proof'))
                        <img src="{{ $proof->temporaryUrl() }}" alt="معاينة الصورة" class="size-20 rounded-md border border-line object-cover">
                    @endif
                    <label class="relative inline-flex w-fit cursor-pointer items-center justify-center rounded-md border border-line bg-surface px-3 py-2 text-sm font-medium transition-colors hover:bg-wheat-soft focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-crust">
                        <span wire:loading.remove wire:target="proof">{{ $proof ? 'اختيار صورة أخرى' : 'اختيار صورة' }}</span>
                        <span wire:loading wire:target="proof">جارٍ الرفع…</span>
                        <input type="file" wire:model="proof" accept="image/png,image/jpeg" class="sr-only">
                    </label>
                    @if ($proof || $errors->has('proof'))
                        <x-button variant="ghost" size="sm" wire:click="discardProof">تراجع عن الصورة</x-button>
                    @endif
                </div>
                @error('proof')
                    <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                @else
                    <p class="text-sm text-ink-muted">PNG أو JPG، حتى 8 ميغابايت. لا يراها إلا من يدير المبادرات.</p>
                @enderror
            </div>
        @endif

        @error('request')
            <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror

        <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="save, proof">تسجيل</x-button>
    </form>

    @if ($exits->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="exits-title">
            <h2 id="exits-title" class="text-lg font-bold">ما خرج من الخبز</h2>

            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الخبز</th>
                        <th scope="col">التاريخ</th>
                        <th scope="col">سجّله</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($exits as $exit)
                        <tr wire:key="exit-{{ $exit->id }}" class="transition-colors md:hover:bg-dough/60">
                            @if ($cancellingId === $exit->id && ! $exit->isCancelled())
                                <td colspan="4">
                                    <form wire:submit="cancel" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                        <x-form.input name="cancelReason" :label="'سبب إلغاء '.$exit->label()" autocomplete="off" placeholder="مثلاً: سُجّل مرتين" autofocus compact />
                                        <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                            <x-button type="submit" variant="danger" size="sm" wire:loading.attr="disabled" wire:target="cancel">تأكيد الإلغاء</x-button>
                                            <x-button variant="secondary" size="sm" wire:click="stopCancelling">تراجع</x-button>
                                        </div>
                                    </form>
                                </td>
                            @else
                                <td class="cell-title">
                                    <div class="flex flex-col gap-0.5">
                                        <span @class(['text-ink-muted line-through' => $exit->isCancelled()])>{{ $exit->label() }}</span>
                                        <span class="text-sm font-normal text-ink-muted">{{ $exit->isWaste() ? $exit->waste_reason : $exit->location.' · استلمه '.$exit->receiver }}</span>
                                        @if ($exit->proof_path)
                                            <details>
                                                <summary class="w-fit cursor-pointer text-sm font-medium text-crust underline">صورة التسليم</summary>
                                                <img src="{{ route('initiatives.proof', $exit) }}" alt="صورة التسليم: {{ $exit->label() }}" loading="lazy" class="mt-2 max-h-96 rounded-md border border-line">
                                            </details>
                                        @endif
                                        @if ($exit->isCancelled())
                                            <span class="text-sm font-normal text-danger-ink">ملغى: {{ $exit->cancelled_reason }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="التاريخ" class="tabular-nums">{{ $exit->created_at->translatedFormat('j F Y، H:i') }}</td>
                                <td data-label="سجّله">{{ $exit->recordedBy->name }}</td>
                                <td @class(['cell-actions', 'max-md:hidden' => $exit->isCancelled()])>
                                    @unless ($exit->isCancelled())
                                        <x-button variant="outline-danger" size="sm" wire:click="startCancelling({{ $exit->id }})">إلغاء</x-button>
                                    @endunless
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <x-pagination :paginator="$exits" />
        </section>
    @endif

    <x-button-link :href="route('initiatives.show', $initiative)" variant="secondary" class="sm:w-fit">رجوع</x-button-link>
</div>
