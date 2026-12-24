@php($trim = fn (?string $kg): string => \App\Support\Numbers::trimDecimal((string) $kg))

<div
    class="mx-auto flex max-w-2xl flex-col gap-5"
    x-data
    x-on:print-document.window="$refs.printer.src = $event.detail.url + '?at=' + Date.now()"
>
    @if ($deposit->status === \App\Enums\FlourDepositStatus::Cancelled)
        <div role="note" class="animate-fade-in rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">ملغى</p>
            <p class="mt-1">
                ألغاه {{ $deposit->cancelledBy?->name }} في {{ $deposit->cancelled_at->translatedFormat('j F Y، H:i') }}.
                السبب: {{ $deposit->cancelled_reason }}
            </p>
            <p class="mt-1">
                @if ($deposit->invoice)
                    أُلغيت فاتورة الأجرة {{ $deposit->invoice->number }} ورُدّت، وأُعيد الطحين للزبون.
                @else
                    لم تُدفع أجرة، ويُعاد الطحين للزبون.
                @endif
            </p>
        </div>
    @endif

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-2xl font-bold tabular-nums">إيصال {{ $deposit->receipt_number }}</h2>
            <x-badge :tone="$deposit->status->tone()">{{ $deposit->status->label() }}</x-badge>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
            <div>
                <dt class="text-sm text-ink-muted">الزبون</dt>
                <dd class="font-medium">{{ $deposit->customer->name }}</dd>
                <dd dir="ltr" class="text-end text-sm text-ink-muted tabular-nums">{{ $deposit->customer->phone }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">الطحين</dt>
                <dd class="text-xl font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($deposit->flour_kg) }}</span> كغ</dd>
                <dd class="text-sm text-ink-muted">
                    {{ $deposit->pricing_mode->label() }}@if ($deposit->bags_count): {{ \App\Support\Arabic::count($deposit->bags_count, 'كيس واحد', 'كيسان', 'أكياس', 'كيساً') }} @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">استلمه</dt>
                <dd class="font-medium">{{ $deposit->receivedBy->name }}، <span class="tabular-nums">{{ $deposit->received_at->translatedFormat('j F، H:i') }}</span></dd>
            </div>
            @if ($deposit->inspectedBy)
                <div>
                    <dt class="text-sm text-ink-muted">فحصه</dt>
                    <dd class="font-medium">{{ $deposit->inspectedBy->name }}، <span class="tabular-nums">{{ $deposit->inspected_at->format('H:i') }}</span></dd>
                </div>
            @endif
        </dl>

        @if ($deposit->status === \App\Enums\FlourDepositStatus::Rejected)
            <p class="rounded-md bg-danger-soft px-3 py-2.5 text-danger-ink">
                <span class="font-bold">مرفوض:</span> {{ $deposit->rejection_reason }}. يُعاد الطحين للزبون.
            </p>
        @endif

        {{-- Paid: the bread owed. --}}
        @if ($deposit->bread_kg_entitled !== null && $deposit->status !== \App\Enums\FlourDepositStatus::Cancelled)
            <div class="grid grid-cols-2 gap-3 border-t border-line pt-4">
                <div>
                    <p class="text-sm text-ink-muted">رصيد الخبز المتبقي</p>
                    <p class="text-3xl font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($deposit->bread_kg_remaining) }}</span> كغ</p>
                </div>
                <div>
                    <p class="text-sm text-ink-muted">من أصل</p>
                    <p class="text-lg font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($deposit->bread_kg_entitled) }}</span> كغ</p>
                    <p class="text-sm text-ink-muted">
                        الأجرة <x-money :amount="$deposit->fee_total" />
                        @if ($deposit->invoice)
                            — فاتورة {{ $deposit->invoice->number }}
                        @endif
                    </p>
                    @if ($deposit->invoice)
                        <x-button
                            variant="ghost"
                            size="sm"
                            class="mt-1 -ms-3"
                            x-on:click="$dispatch('print-document', { url: '{{ route('invoices.print', $deposit->invoice) }}' })"
                        >
                            طباعة الإيصال (نسخة)
                        </x-button>
                    @endif
                </div>
            </div>
        @endif
    </section>

    {{-- Waiting for inspection --}}
    @if ($canInspect)
        <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="inspect-title">
            <h2 id="inspect-title" class="text-lg font-bold">الفحص</h2>

            @if ($rejecting)
                <form wire:submit="reject" class="flex flex-col gap-4" novalidate>
                    <x-form.input name="rejectionReason" label="سبب الرفض" autocomplete="off" placeholder="مسوس، رطب، غير نظيف..." autofocus />
                    <div class="flex gap-2 *:flex-1">
                        <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="reject">رفض الطحين</x-button>
                        <x-button variant="secondary" wire:click="$set('rejecting', false)">رجوع</x-button>
                    </div>
                </form>
            @else
                <div class="flex gap-2 *:flex-1">
                    <x-button variant="outline-success" wire:click="accept" wire:loading.attr="disabled" wire:target="accept">مقبول</x-button>
                    <x-button variant="outline-danger" wire:click="$set('rejecting', true)">مرفوض</x-button>
                </div>
            @endif
        </section>
    @elseif ($deposit->status === \App\Enums\FlourDepositStatus::Pending)
        <p class="rounded-md bg-warning-soft px-3 py-2.5 text-warning-ink">بانتظار فحص المراقب.</p>
    @endif

    {{-- Waiting for the fee --}}
    @if ($canPay)
        <form wire:submit="pay" class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="pay-title" novalidate>
            <h2 id="pay-title" class="text-lg font-bold">دفع الأجرة</h2>

            @if ($exceedsBags)
                <p role="alert" class="rounded-md bg-warning-soft px-3 py-2.5 text-sm font-medium text-warning-ink">
                    الوزن أكبر من {{ \App\Support\Arabic::count($deposit->bags_count, 'كيس واحد كامل', 'كيسين كاملين', 'أكياس كاملة', 'كيساً كاملاً') }}. الأعدل أن يُحاسَب الزبون بالكيلو.
                </p>
            @endif

            @if ($quoteError)
                <p role="alert" class="rounded-md bg-danger-soft px-3 py-2.5 font-medium text-danger-ink">{{ $quoteError }}</p>
            @elseif ($quote)
                <dl class="flex flex-col divide-y divide-line">
                    <div class="flex justify-between gap-4 py-2 first:pt-0">
                        <dt class="text-ink-muted">
                            <span dir="ltr" class="tabular-nums">{{ $trim($quote['quantity']) }}</span> {{ $quote['unit']->symbol() }}
                            × <x-money :amount="$quote['price']->value" />
                        </dt>
                        <dd><x-money :amount="$quote['subtotal']" /></dd>
                    </div>
                    @if (bccomp($quote['rounding'], '0', 2) !== 0)
                        <div class="flex justify-between gap-4 py-2">
                            <dt class="text-ink-muted">التقريب</dt>
                            <dd dir="ltr" class="tabular-nums">{{ \App\Support\Money::format($quote['rounding']) }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between gap-4 py-2 text-lg font-bold">
                        <dt>الأجرة</dt>
                        <dd><x-money :amount="$quote['total']" /></dd>
                    </div>
                    <div class="flex justify-between gap-4 py-2 last:pb-0">
                        <dt class="text-ink-muted">رصيد الخبز بعد الدفع</dt>
                        <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($quote['bread_kg']) }}</span> كغ</dd>
                    </div>
                </dl>

                <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="طريقة الدفع">
                    @foreach (\App\Enums\PaymentMethod::cases() as $option)
                        @php($disabled = $option === \App\Enums\PaymentMethod::Cash && ! $canTakeCash)
                        <label @class([
                            'relative flex items-center justify-center rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft',
                            'cursor-pointer' => ! $disabled,
                            'cursor-not-allowed opacity-50' => $disabled,
                        ])>
                            <input type="radio" wire:model.live="method" value="{{ $option->value }}" class="sr-only" @disabled($disabled)>
                            {{ $option->label() }}
                        </label>
                    @endforeach
                </div>

                @error('method')
                    <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                @enderror

                @if (! $canTakeCash)
                    <p class="text-sm text-ink-muted">النقد يحتاج وردية مفتوحة اليوم. <a href="{{ route('shift') }}" wire:navigate class="text-crust underline-offset-4 hover:underline">الوردية</a></p>
                @endif

                @if ($method === 'transfer')
                    <div class="grid animate-fade-in gap-4 sm:grid-cols-2">
                        <x-form.select name="transferMethodId" label="تطبيق التحويل" wire:model="transferMethodId">
                            <option value="">اختر...</option>
                            @foreach ($transferMethods as $transferMethod)
                                <option value="{{ $transferMethod->id }}">{{ $transferMethod->name }}</option>
                            @endforeach
                        </x-form.select>
                        <x-form.input name="reference" label="رقم الحوالة" autocomplete="off" ltr />
                    </div>
                @endif

                <x-form.actions>
                    <x-button type="submit" size="lg" wire:loading.attr="disabled" wire:target="pay">دفع <x-money :amount="$quote['total']" /></x-button>
                </x-form.actions>
            @endif
        </form>
    @elseif ($deposit->status === \App\Enums\FlourDepositStatus::Accepted)
        <p class="rounded-md bg-warning-soft px-3 py-2.5 text-warning-ink">مقبول، بانتظار دفع الأجرة عند الكاشير.</p>
    @endif

    {{-- Bread drawn from the balance --}}
    @if ($canWithdraw)
        <form wire:submit="reviewWithdrawal" class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="withdraw-title" novalidate>
            <h2 id="withdraw-title" class="text-lg font-bold">سحب خبز</h2>

            @if ($reviewingWithdrawal && $remainingAfter !== null)
                {{-- The check before handing out: the right customer, the right weight. --}}
                <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-wheat-soft p-4">
                    <p class="leading-relaxed">
                        سيُسلَّم <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($breadKg) }}</span> كغ</span>
                        إلى <span class="font-bold">{{ $deposit->customer->name }}</span>
                        (<span dir="ltr" class="tabular-nums">{{ $deposit->customer->phone }}</span>)،
                        ويبقى <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($remainingAfter) }}</span> كغ</span>.
                    </p>
                    <p class="text-sm font-medium">اسأل الزبون عن اسمه قبل التسليم: الإيصال وحده لا يكفي.</p>

                    <div class="flex gap-2 *:flex-1">
                        <x-button wire:click="withdraw" wire:loading.attr="disabled" wire:target="withdraw">تسليم الخبز</x-button>
                        <x-button variant="secondary" wire:click="backToWithdrawal">تعديل</x-button>
                    </div>
                </div>
            @else
                <div class="flex flex-wrap items-end gap-3">
                    <div class="min-w-40 flex-1">
                        <x-form.input name="breadKg" label="وزن الخبز (كغ)" inputmode="decimal" autocomplete="off" placeholder="0.000" ltr />
                    </div>
                    <x-button variant="secondary" wire:click="takeAll">الرصيد كله</x-button>
                </div>

                <x-form.actions>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="reviewWithdrawal">مراجعة</x-button>
                </x-form.actions>
            @endif
        </form>
    @endif

    {{-- Every withdrawal, newest first --}}
    @if ($deposit->withdrawals->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="withdrawals-title">
            <h2 id="withdrawals-title" class="text-lg font-bold">السحوبات</h2>

            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($deposit->withdrawals as $withdrawal)
                    <li wire:key="withdrawal-{{ $withdrawal->id }}" class="flex flex-col gap-2 py-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <span @class(['font-bold', 'text-ink-muted line-through' => $withdrawal->reversal && bccomp($withdrawal->reversal->bread_kg, $withdrawal->bread_kg, 3) === 0])>
                                <span dir="ltr" class="tabular-nums">{{ $trim($withdrawal->bread_kg) }}</span> كغ
                            </span>
                            <span class="flex items-center gap-3 text-sm text-ink-muted">
                                <span>{{ $withdrawal->user->name }}، <span class="tabular-nums">{{ $withdrawal->created_at->translatedFormat('j F، H:i') }}</span></span>
                                <x-button
                                    variant="ghost"
                                    size="sm"
                                    x-on:click="$dispatch('print-document', { url: '{{ route('flour.withdrawals.print', $withdrawal) }}' })"
                                >
                                    طباعة
                                </x-button>
                                @if ($canCorrect && ! $withdrawal->reversal && $correctingId !== $withdrawal->id)
                                    <x-button variant="ghost" size="sm" wire:click="startCorrecting({{ $withdrawal->id }})">تصحيح</x-button>
                                @endif
                            </span>
                        </div>

                        @if ($withdrawal->reversal)
                            <p class="rounded-md bg-warning-soft px-3 py-2 text-sm text-warning-ink">
                                صُحّح: أُعيد <span dir="ltr" class="tabular-nums">{{ $trim($withdrawal->reversal->bread_kg) }}</span> كغ إلى الرصيد
                                ({{ $withdrawal->reversal->user->name }}). السبب: {{ $withdrawal->reversal->reason }}
                            </p>
                        @endif

                        {{-- Correcting: rare and sensitive, so the reason is required and logged. --}}
                        @if ($correctingId === $withdrawal->id)
                            <form wire:submit="correct" class="flex animate-fade-in flex-col gap-3 rounded-md border border-warning/40 p-3" novalidate>
                                <div class="grid gap-3 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                    <x-form.input name="correctionKg" label="يُعاد للرصيد (كغ)" inputmode="decimal" autocomplete="off" compact ltr />
                                    <x-form.input name="correctionReason" label="السبب" autocomplete="off" placeholder="مثلاً: كُتب 10 بدل 1" compact />
                                </div>
                                <div class="flex gap-2 *:flex-1">
                                    <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="correct">إعادة إلى الرصيد</x-button>
                                    <x-button variant="secondary" size="sm" wire:click="stopCorrecting">إلغاء</x-button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- Cancelling: unpaid here; paid with its invoice, where the fee is given back. --}}
    @if ($canCancel && $cancelling)
        <form wire:submit="cancelDeposit" class="flex animate-fade-in flex-col gap-4 rounded-lg border border-danger/40 bg-surface p-4 sm:p-5" novalidate>
            <div>
                <h2 class="text-lg font-bold text-danger-ink">إلغاء الإيصال {{ $deposit->receipt_number }}</h2>
                <p class="mt-1 text-ink-muted">لم تُدفع أجرته ولم يدخل طحينه المخزن: يُعاد الطحين للزبون. يبقى الإيصال برقمه بحالة «ملغى»، ويُسجَّل اسمك والسبب.</p>
            </div>
            <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: رحل الزبون ولم يدفع" autofocus />
            <div class="flex gap-2 *:flex-1">
                <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancelDeposit">إلغاء الإيصال</x-button>
                <x-button variant="secondary" wire:click="$set('cancelling', false)">تراجع</x-button>
            </div>
        </form>
    @endif

    @if ($canCancelPaid)
        <p class="rounded-md border border-line bg-surface px-4 py-3 text-ink-muted">
            لم يُسحب من هذا الإيصال شيء. لإلغائه ألغِ فاتورة أجرته
            <a href="{{ route('invoices.show', $deposit->invoice) }}" wire:navigate class="font-medium text-crust underline-offset-4 hover:underline">{{ $deposit->invoice->number }}</a>:
            تُرد الأجرة، ويُعاد الطحين للزبون.
        </p>
    @endif

    <div class="flex flex-wrap gap-2 max-sm:*:w-full">
        <x-button-link :href="route('flour.index')" variant="secondary">رجوع إلى خدمة الطحين</x-button-link>
        @if ($canCancel && ! $cancelling)
            <x-button variant="outline-danger" wire:click="$set('cancelling', true)" class="sm:ms-auto">إلغاء الإيصال</x-button>
        @endif
    </div>

    {{-- Prints out of sight: the page inside prints itself once loaded. --}}
    <iframe x-ref="printer" title="طباعة" tabindex="-1" aria-hidden="true" class="pointer-events-none fixed start-0 top-0 size-0 border-0 opacity-0"></iframe>
</div>
