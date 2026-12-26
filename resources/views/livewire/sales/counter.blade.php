{{--
    The sale counter. One form: the choices on the start side, the total and
    "حفظ" on the end side (from xl), or the total and "حفظ" stuck to the
    bottom of the screen on phones and tablets, always one tap away.
--}}
<form
    wire:submit="save"
    x-data="saleKeys"
    x-on:keydown.window="onKey($event)"
    x-on:print-invoice.window="$refs.printer.src = $event.detail.url + '?at=' + Date.now()"
    class="mx-auto grid max-w-6xl items-start gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]" novalidate>
    <div class="flex min-w-0 flex-col gap-6">
        {{-- Can cash be taken? --}}
        @if (! $shift)
            <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-warning-soft px-4 py-3 text-warning-ink">
                <p class="font-medium">لا توجد وردية مفتوحة: البيع بالتحويل فقط حتى تفتح وردية.</p>
                <x-button-link :href="route('shift')" variant="secondary" size="sm">فتح وردية</x-button-link>
            </div>
        @elseif ($shift->isLeftOver())
            <div role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
                {{-- After an outage that ran past the start of the day: the book first, its cash is in this drawer. --}}
                <p>
                    <span class="font-medium">ورديتك مفتوحة منذ {{ $shift->opened_at->translatedFormat('l j F') }}. أغلقها بعدّ النقد قبل البيع النقدي.</span>
                    وإن كتبتَ فيها مبيعات في دفتر الانقطاع فأدخلها قبل إغلاقها، فبعده لا تدخلها.
                </p>
                <div class="flex gap-2">
                    <x-button-link :href="route('sell.paper')" variant="secondary" size="sm">مبيعات الدفتر</x-button-link>
                    <x-button-link :href="route('shift')" variant="secondary" size="sm">الوردية</x-button-link>
                </div>
            </div>
        @endif

        @if ($priceError)
            <div role="alert" class="rounded-md bg-danger-soft px-4 py-3 font-medium text-danger-ink">
                {{ $priceError }} لا بيع قبل تحديد السعر.
            </div>
        @endif

        {{-- Whose bread: shown only while an initiative has bread to sell. --}}
        @if ($initiatives->isNotEmpty() || $initiativeId !== '')
            <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="kind-title">
                <h2 id="kind-title" class="text-lg font-bold">نوع البيع</h2>

                <div class="grid grid-cols-2 gap-3" role="radiogroup" aria-labelledby="kind-title">
                    @foreach (['' => 'عادي'] + $initiatives->pluck('name', 'id')->all() as $id => $name)
                        <label
                            wire:key="kind-{{ $id }}"
                            class="relative flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-line px-3 py-3 text-center font-bold transition-colors has-checked:border-crust has-checked:bg-wheat-soft"
                        >
                            <input type="radio" wire:model.live="initiativeId" value="{{ $id }}" class="sr-only">
                            {{ $name }}
                            @if ($id !== '')
                                <span class="text-sm font-normal text-ink-muted">مدعوم</span>
                            @endif
                        </label>
                    @endforeach
                </div>

                @if ($personLimit !== null)
                    <div class="animate-fade-in" wire:key="person-{{ $initiativeId }}">
                        <x-form.input
                            name="personId"
                            label="رقم هوية الزبون"
                            inputmode="numeric"
                            maxlength="9"
                            autocomplete="off"
                            :hint="'الحد '.\App\Support\Numbers::trimDecimal($personLimit).' كغ للشخص في اليوم. الرقم نفسه لا يُحفظ.'"
                            ltr
                        />
                    </div>
                @endif

                @error('initiativeId')
                    <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                @enderror
            </section>
        @endif

        {{-- The weight --}}
        <section class="@container flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="weight-title">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="weight-title" class="text-lg font-bold">الوزن</h2>
                @if ($price)
                    <p class="text-ink-muted">سعر الكيلو <x-money :amount="$price" class="font-bold text-ink" /></p>
                @endif
            </div>

            <div class="grid grid-cols-2 gap-3 @sm:grid-cols-4">
                @foreach ($quickWeights as $weight)
                    @php($selected = preg_match('/^\d{1,3}(\.\d{1,3})?$/', $quantity) === 1 && bccomp($quantity, $weight, 3) === 0)
                    <button
                        type="button"
                        wire:key="weight-{{ $weight }}"
                        wire:click="selectWeight('{{ $weight }}')"
                        data-weight
                        aria-pressed="{{ $selected ? 'true' : 'false' }}"
                        @class([
                            'flex h-20 flex-col items-center justify-center rounded-lg border-2 transition-[background-color,border-color,color,transform] duration-150 active:scale-[0.97] @md:h-24',
                            'border-crust bg-crust text-white' => $selected,
                            'border-transparent bg-wheat-soft text-ink hover:border-wheat' => ! $selected,
                        ])
                    >
                        <span class="text-3xl font-bold tabular-nums" dir="ltr">{{ $weight }}</span>
                        <span @class(['text-sm', 'text-white/80' => $selected, 'text-ink-muted' => ! $selected])>كغ</span>
                    </button>
                @endforeach
            </div>

            <x-form.input
                name="quantity"
                label="وزن آخر (كغ)"
                inputmode="decimal"
                autocomplete="off"
                placeholder="مثلاً 2.75"
                :hint="$quoteError"
                x-ref="quantity"
                live
                ltr
            />

            {{-- Only where there is a mouse, i.e. probably a keyboard too. --}}
            <p class="hidden text-sm text-ink-muted pointer-fine:block">
                من لوحة المفاتيح: اكتب الوزن مباشرة ثم <kbd class="rounded-sm border border-line bg-dough px-1.5 font-sans">Enter</kbd> للحفظ.
            </p>
        </section>

        {{-- How the customer pays --}}
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="payment-title">
            <h2 id="payment-title" class="text-lg font-bold">الدفع</h2>

            <div class="grid grid-cols-2 gap-3" role="radiogroup" aria-label="طريقة الدفع">
                @foreach (\App\Enums\PaymentMethod::cases() as $option)
                    @php($disabled = $option === \App\Enums\PaymentMethod::Cash && ! $canTakeCash)
                    <label @class([
                        'relative flex items-center justify-center gap-2 rounded-lg border-2 px-3 py-4 text-lg font-bold transition-colors',
                        'has-checked:border-crust has-checked:bg-wheat-soft',
                        'cursor-pointer border-line' => ! $disabled,
                        'cursor-not-allowed border-line opacity-50' => $disabled,
                    ])>
                        <input type="radio" wire:model.live="method" value="{{ $option->value }}" class="sr-only" @disabled($disabled)>
                        {{ $option->label() }}
                    </label>
                @endforeach
            </div>

            @error('method')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror

            @if ($method === 'transfer')
                <div class="grid animate-fade-in gap-4 sm:grid-cols-2" wire:key="transfer-fields">
                    <x-form.select name="transferMethodId" label="تطبيق التحويل" wire:model="transferMethodId">
                        <option value="">اختر...</option>
                        @foreach ($transferMethods as $transferMethod)
                            <option value="{{ $transferMethod->id }}">{{ $transferMethod->name }}</option>
                        @endforeach
                    </x-form.select>

                    <x-form.input
                        name="reference"
                        label="رقم الحوالة"
                        autocomplete="off"
                        hint="تأكد من وصولها في تطبيق البنك، لا من صورة يعرضها الزبون."
                        ltr
                    />
                </div>
            @else
                {{-- The change: for the cashier only, never saved. --}}
                <div class="flex animate-fade-in flex-col gap-3" wire:key="cash-fields">
                    <x-form.input name="received" label="المبلغ المستلم (اختياري، لحساب الباقي)" inputmode="decimal" autocomplete="off" placeholder="0.00" live ltr />

                    <div class="flex flex-wrap gap-2">
                        @foreach (\App\Livewire\Sales\Counter::NOTES as $note)
                            <x-button variant="secondary" size="sm" wire:click="setReceived('{{ $note }}')" wire:key="note-{{ $note }}">
                                <span class="tabular-nums">{{ $note }}</span>
                            </x-button>
                        @endforeach
                    </div>
                </div>
            @endif
        </section>

        {{-- A discount: only for those who may give one, folded away until needed. --}}
        @if ($canDiscount)
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-label="الخصم">
                <label class="flex cursor-pointer items-center justify-between gap-3">
                    <span class="text-lg font-bold">خصم</span>
                    <input type="checkbox" wire:model.live="discounting" class="size-5 accent-crust">
                </label>

                @if ($discounting)
                    <div class="grid animate-fade-in gap-4 sm:grid-cols-2" wire:key="discount-fields">
                        <x-form.input
                            name="discount"
                            label="مبلغ الخصم (شيكل)"
                            inputmode="decimal"
                            autocomplete="off"
                            placeholder="0.00"
                            :hint="$discountError ?? ($maxDiscountPercent === null
                                ? 'بلا حد.'
                                : 'حدّك '.\App\Support\Numbers::trimDecimal($maxDiscountPercent).'%'.($maxDiscountAmount !== null ? '، أي '.\App\Support\Money::display($maxDiscountAmount).' لهذه الفاتورة.' : ' من الفاتورة.'))"
                            live
                            ltr
                        />
                        <x-form.input name="discountReason" label="السبب" autocomplete="off" placeholder="مثلاً: زبون دائم" />
                    </div>
                @endif
            </section>
        @endif

        {{--
            The cashier's own latest invoices, read from the database: still
            here after a page refresh or the next sale, so a receipt that came
            out badly can always be printed again (marked as a copy).
        --}}
        @if ($recentInvoices->isNotEmpty())
            <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="recent-title">
                <h2 id="recent-title" class="text-lg font-bold">آخر فواتيري</h2>

                <ul class="flex flex-col divide-y divide-line">
                    @foreach ($recentInvoices as $invoice)
                        <li
                            wire:key="recent-{{ $invoice->id }}"
                            @class([
                                'flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-2.5 first:pt-0 last:pb-0',
                                'animate-fade-in' => $loop->first,
                            ])
                        >
                            <p class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-bold">فاتورة {{ $invoice->number }}</span>
                                <span class="text-sm text-ink-muted tabular-nums">{{ $invoice->issued_at->format('H:i') }}</span>
                                <span class="font-medium">{{ \App\Support\Money::display($invoice->total) }}</span>
                                <span class="text-sm text-ink-muted">{{ $invoice->payments->first()?->methodLabel() }}</span>
                                @if ($invoice->isCancelled())
                                    <x-badge tone="danger">ملغاة</x-badge>
                                @endif
                            </p>

                            {{-- The printer jammed or ran out of paper: print again, marked as a copy. --}}
                            <x-button
                                variant="secondary"
                                size="sm"
                                x-on:click="$dispatch('print-invoice', { url: '{{ route('invoices.print', $invoice) }}' })"
                            >
                                إعادة الطباعة (نسخة)
                            </x-button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- After the internet was down: the sales written in the paper book, at their own times. --}}
        <p class="text-sm text-ink-muted">
            انقطع الإنترنت وكتبتَ المبيعات في الدفتر؟
            <a href="{{ route('sell.paper') }}" wire:navigate class="font-medium text-crust underline-offset-4 hover:underline">أدخل مبيعات الدفتر</a>
        </p>
    </div>

    {{-- Prints the invoice out of sight: the page inside prints itself once loaded. --}}
    <iframe x-ref="printer" title="طباعة الفاتورة" tabindex="-1" aria-hidden="true" class="pointer-events-none fixed start-0 top-0 size-0 border-0 opacity-0"></iframe>

    {{-- The total and حفظ --}}
    <aside class="flex flex-col gap-4 max-xl:sticky max-xl:bottom-0 max-xl:z-10 max-xl:-mx-4 max-xl:-mb-4 lg:max-xl:-mx-8 lg:max-xl:-mb-8 lg:max-xl:px-8 max-xl:border-t max-xl:border-line max-xl:bg-surface/95 max-xl:px-4 max-xl:py-3 max-xl:pb-[max(0.75rem,env(safe-area-inset-bottom))] max-xl:backdrop-blur-sm xl:sticky xl:top-6 xl:rounded-lg xl:border xl:border-line xl:bg-surface xl:p-5">
        @if ($confirmingWeight)
            <div role="alertdialog" aria-labelledby="unusual-weight" class="flex animate-fade-in flex-col gap-3 rounded-md bg-warning-soft p-3 text-warning-ink">
                <p id="unusual-weight" class="font-medium">
                    الوزن <span dir="ltr" class="font-bold">{{ \App\Support\Numbers::trimDecimal($quantity) }}</span> كغ أكبر من المعتاد
                    (<span dir="ltr">{{ \App\Support\Numbers::trimDecimal($unusualWeight) }}</span> كغ). هل هو صحيح؟
                </p>
                <div class="flex gap-2 *:flex-1">
                    <x-button wire:click="confirmWeight">نعم، احفظ</x-button>
                    <x-button variant="secondary" wire:click="cancelWeight">تعديل الوزن</x-button>
                </div>
            </div>
        @endif

        <dl class="hidden flex-col gap-2 text-ink-muted xl:flex">
            <div class="flex justify-between">
                <dt>المجموع</dt>
                <dd>@if ($quote) <x-money :amount="$quote['subtotal']" /> @else — @endif</dd>
            </div>
            @if ($quote && bccomp($quote['discount'], '0', 2) > 0)
                <div class="flex justify-between">
                    <dt>الخصم</dt>
                    <dd>− <x-money :amount="$quote['discount']" /></dd>
                </div>
            @endif
            <div class="flex justify-between">
                <dt>التقريب</dt>
                <dd dir="ltr">@if ($quote) {{ \App\Support\Money::format($quote['rounding']) }} @else — @endif</dd>
            </div>
        </dl>

        <div class="flex items-center justify-between gap-4 xl:flex-col xl:items-stretch">
            <div class="min-w-0 xl:border-t xl:border-line xl:pt-4">
                <p class="text-sm text-ink-muted">الإجمالي</p>
                <p class="text-3xl font-bold xl:text-4xl" aria-live="polite">
                    @if ($quote) <x-money :amount="$quote['total']" /> @else <span class="text-ink-muted">—</span> @endif
                </p>
                @if ($quote && bccomp($quote['discount'], '0', 2) > 0)
                    <p class="text-sm text-ink-muted xl:hidden">بعد خصم <x-money :amount="$quote['discount']" /></p>
                @endif
                @if ($change !== null && $method === 'cash')
                    <p @class([
                        'mt-1 text-sm font-medium',
                        'text-success-ink' => bccomp($change, '0', 2) >= 0,
                        'text-danger-ink' => bccomp($change, '0', 2) < 0,
                    ])>
                        @if (bccomp($change, '0', 2) >= 0)
                            الباقي للزبون: <x-money :amount="$change" class="font-bold" />
                        @else
                            ناقص: <x-money :amount="ltrim($change, '-')" class="font-bold" />
                        @endif
                    </p>
                @endif
            </div>

            <x-button
                type="submit"
                size="lg"
                class="shrink-0 max-xl:min-w-36 xl:w-full"
                wire:loading.attr="disabled"
                wire:target="save,confirmWeight"
                :disabled="$priceError !== null || $confirmingWeight"
            >
                حفظ
            </x-button>
        </div>
    </aside>
</form>
