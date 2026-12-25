<div
    class="mx-auto flex max-w-3xl flex-col gap-5"
    x-data
    x-on:print-invoice.window="$refs.printer.src = $event.detail.url + '?at=' + Date.now()"
>
    @if ($invoice->isCancelled())
        <div role="note" class="rounded-md bg-danger-soft px-4 py-3 text-danger-ink">
            <p class="font-bold">ملغاة</p>
            <p class="mt-1">
                ألغاها {{ $invoice->cancelledBy?->name }} في {{ $invoice->cancelled_at->translatedFormat('j F Y، H:i') }}.
                السبب: {{ $invoice->cancelled_reason }}
            </p>
        </div>
    @endif

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-2xl font-bold tabular-nums">فاتورة {{ $invoice->number }}</h2>
            <div class="flex gap-2">
                <x-badge>{{ $invoice->type->label() }}</x-badge>
                <x-badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-badge>
            </div>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-ink-muted">التاريخ</dt>
                <dd class="font-medium tabular-nums">{{ $invoice->issued_at->translatedFormat('j F Y، H:i') }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">الكاشير</dt>
                <dd class="font-medium">{{ $invoice->issuedBy->name }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">الوردية</dt>
                <dd class="font-medium">
                    @if ($invoice->shift)
                        <a href="{{ route('invoices.index', ['shift' => $invoice->shift_id]) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">#{{ $invoice->shift_id }}</a>
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">العميل</dt>
                <dd class="font-medium">
                    @if ($invoice->customer?->isInstitution() && Gate::allows('viewStatement', $invoice->customer))
                        {{-- An institution: its statement of account. --}}
                        <a href="{{ route('institutions.statement', $invoice->customer) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $invoice->customer->name }}</a>
                    @else
                        {{ $invoice->customer?->name ?? 'زبون عابر' }}
                    @endif
                </dd>
            </div>
            @if ($invoice->recipient_name !== null)
                {{-- An institution's bread, and who took it. --}}
                <div>
                    <dt class="text-sm text-ink-muted">المستلم</dt>
                    <dd class="font-medium">{{ $invoice->recipient_name }}</dd>
                </div>
            @endif
            @if ($invoice->paper_reference !== null)
                {{-- Sold while the internet was down: issued at the time on its page, entered later. --}}
                <div>
                    <dt class="text-sm text-ink-muted">من دفتر الانقطاع</dt>
                    <dd class="font-medium">الورقة <span class="tabular-nums">{{ $invoice->paper_reference }}</span>، أُدخلت <span class="tabular-nums">{{ $invoice->created_at?->translatedFormat('j F، H:i') }}</span></dd>
                </div>
            @endif
            @if ($invoice->initiative)
                <div>
                    <dt class="text-sm text-ink-muted">بيع مدعوم من مبادرة</dt>
                    <dd class="font-medium">{{ $invoice->initiative->name }}</dd>
                </div>
            @endif
            @if ($invoice->order)
                <div>
                    <dt class="text-sm text-ink-muted">الطلب</dt>
                    <dd class="font-medium">
                        @if ($canSeeOrder)
                            <a href="{{ route('orders.edit', $invoice->order) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">#<span class="tabular-nums">{{ $invoice->order_id }}</span></a>
                        @else
                            #<span class="tabular-nums">{{ $invoice->order_id }}</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">تستحق في</dt>
                    <dd class="font-medium tabular-nums">{{ $invoice->due_date?->translatedFormat('j F Y') }}</dd>
                </div>
            @endif
            <div>
                <dt class="text-sm text-ink-muted">طُبعت</dt>
                <dd class="font-medium">{{ $invoice->printed_count === 0 ? 'لم تُطبع' : $invoice->printed_count.' مرة' }}</dd>
            </div>
        </dl>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="items-title">
        <h2 id="items-title" class="text-lg font-bold">البنود</h2>

        <x-table>
            <thead>
                <tr>
                    <th scope="col">البند</th>
                    <th scope="col">الكمية</th>
                    <th scope="col">السعر</th>
                    <th scope="col">المبلغ</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->items as $item)
                    <tr wire:key="item-{{ $item->id }}">
                        <td class="cell-title">{{ $item->description }}</td>
                        <td data-label="الكمية"><span><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($item->quantity) }}</span> {{ $item->unit->symbol() }}</span></td>
                        <td data-label="السعر"><x-money :amount="$item->unit_price" /></td>
                        <td data-label="المبلغ" class="font-medium"><x-money :amount="$item->total" /></td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    </section>

    <section class="rounded-lg border border-line bg-surface p-4 sm:p-5" aria-label="المبالغ">
        <dl class="flex flex-col divide-y divide-line">
            <div class="flex justify-between gap-4 py-2 first:pt-0">
                <dt class="text-ink-muted">المجموع</dt>
                <dd><x-money :amount="$invoice->subtotal" /></dd>
            </div>
            @if (bccomp($invoice->discount, '0', 2) !== 0)
                <div class="flex justify-between gap-4 py-2">
                    <dt class="text-ink-muted">الخصم <span class="text-sm">({{ $invoice->discount_reason }})</span></dt>
                    <dd>− <x-money :amount="$invoice->discount" /></dd>
                </div>
            @endif
            <div class="flex justify-between gap-4 py-2">
                <dt class="text-ink-muted">التقريب</dt>
                <dd dir="ltr" class="tabular-nums">{{ \App\Support\Money::format($invoice->rounding) }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-2 text-lg font-bold">
                <dt>الإجمالي</dt>
                <dd><x-money :amount="$invoice->total" /></dd>
            </div>
            <div class="flex justify-between gap-4 py-2">
                <dt class="text-ink-muted">المدفوع</dt>
                <dd><x-money :amount="$invoice->paid" /></dd>
            </div>
            @if (bccomp($invoice->balance(), '0', 2) > 0 && ! $invoice->isCancelled())
                <div class="flex justify-between gap-4 py-2 font-medium text-danger-ink last:pb-0">
                    <dt>المتبقي</dt>
                    <dd><x-money :amount="$invoice->balance()" /></dd>
                </div>
            @endif
        </dl>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="payments-title">
        <h2 id="payments-title" class="text-lg font-bold">الدفعات</h2>

        @if ($invoice->payments->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا دفعات.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الطريقة</th>
                        <th scope="col">رقم الحوالة</th>
                        <th scope="col">المبلغ</th>
                        <th scope="col">استلمها</th>
                        <th scope="col">الحالة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->payments as $payment)
                        <tr wire:key="payment-{{ $payment->id }}">
                            <td class="cell-title">{{ $payment->kind === \App\Enums\PaymentKind::Refund ? 'مردود — ' : '' }}{{ $payment->methodLabel() }}</td>
                            <td data-label="رقم الحوالة"><span dir="ltr">{{ $payment->reference ?? '—' }}</span></td>
                            <td data-label="المبلغ"><x-money :amount="$payment->pivot->amount" /></td>
                            <td data-label="استلمها">{{ $payment->receivedBy->name }}، <span class="tabular-nums">{{ $payment->received_at->format('H:i') }}</span></td>
                            <td data-label="الحالة">
                                <x-badge :tone="$payment->status->tone()">{{ $payment->status->label() }}</x-badge>
                                @if ($payment->rejected_reason)
                                    {{-- A transfer that never arrived: it settles nothing, and here is why. --}}
                                    <p class="mt-1 text-sm text-danger-ink">رفضها {{ $payment->rejectedBy?->name }}: {{ $payment->rejected_reason }}</p>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    {{-- An institution's invoice: where to pay, as the accounts were when it was issued. --}}
    @if ($invoice->accountsToPayInto() !== [])
        <section class="flex flex-col gap-3" aria-labelledby="transfer-accounts-title">
            <h2 id="transfer-accounts-title" class="text-lg font-bold">للدفع بالتحويل</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($invoice->accountsToPayInto() as $account)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                        <span>
                            <span class="font-bold">{{ $account['name'] }}</span>
                            @if ($account['holder'])
                                <span class="text-sm text-ink-muted">باسم {{ $account['holder'] }}</span>
                            @endif
                        </span>
                        <span dir="ltr" class="font-bold tabular-nums">{{ $account['number'] }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="text-sm text-ink-muted">كما كانت عند إصدار الفاتورة، وهي ما طُبع للمؤسسة.</p>
        </section>
    @endif

    {{-- Cancelling: for whoever may, folded away until asked for. --}}
    @if ($depositBlocksCancel)
        <p role="note" class="rounded-md border border-line bg-surface px-4 py-3 text-ink-muted">
            هذه أجرة إيصال الطحين {{ $deposit->receipt_number }}، وسُحب منه خبز، فلا تُلغى: الخبز المسحوب سُلّم ولا يعود.
        </p>
    @endif

    @if ($canCancel && ! $cancelling)
        <div class="flex justify-end">
            <x-button variant="outline-danger" wire:click="startCancelling" class="max-sm:w-full">إلغاء الفاتورة</x-button>
        </div>
    @endif

    @if ($canCancel && $cancelling)
        <form wire:submit="review" class="flex animate-fade-in flex-col gap-5 rounded-lg border border-danger/40 bg-surface p-4 sm:p-5" novalidate>
            <div>
                <h2 class="text-lg font-bold text-danger-ink">إلغاء الفاتورة {{ $invoice->number }}</h2>
                <p class="mt-1 text-ink-muted">
                    تبقى في السجل برقمها بحالة «ملغاة»، ويُسجَّل اسمك والسبب.
                    @if ($deposit)
                        وهي أجرة إيصال الطحين {{ $deposit->receipt_number }}: يُلغى معها ويُعاد الطحين للزبون.
                    @endif
                    @if ($reopensOrder)
                        وهي فاتورة تسليم الطلب #{{ $invoice->order_id }}: يعود الطلب جاهزاً لتسليمه من جديد بالوزن الصحيح.
                    @endif
                </p>
            </div>

            @if ($reviewing)
                {{-- Step two: say exactly what will happen, before it becomes final. --}}
                <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-danger-soft p-4 text-danger-ink">
                    <p class="leading-relaxed">
                        ستُلغى الفاتورة {{ $invoice->number }}
                        @if (bccomp($invoice->paid, '0', 2) > 0 && $refundMethod === \App\Livewire\Invoices\Show::TO_CREDIT)
                            ويعود <x-money :amount="$invoice->paid" class="font-bold" /> رصيداً لـ{{ $invoice->customer?->name }}، يُخصم مما عليها أو من فاتورتها القادمة. لا يخرج نقد من الدرج.
                        @elseif (bccomp($invoice->paid, '0', 2) > 0)
                            ويُرد <x-money :amount="$invoice->paid" class="font-bold" />
                            @if ($refundMethod === 'cash')
                                نقداً من درج وردية {{ $refundShift?->user->name }}، فينقص النقد المتوقع فيها.
                            @else
                                تحويلاً عبر {{ $refundTransferMethod?->name }} برقم <span dir="ltr" class="font-bold">{{ \App\Services\PaymentService::normalizeReference($reference) }}</span>.
                            @endif
                        @else
                            ولا مبلغ يُرد.
                        @endif
                    </p>
                    @if ($deposit)
                        <p class="leading-relaxed">
                            ويُلغى معها إيصال الطحين {{ $deposit->receipt_number }}، ويخرج من المخزن
                            <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($deposit->flour_kg) }}</span> كغ طحين</span>
                            يُعاد إلى {{ $deposit->customer?->name ?? $invoice->customer?->name }}.
                        </p>
                    @endif
                    @if ($reopensOrder)
                        <p class="leading-relaxed">
                            ويعود الطلب #{{ $invoice->order_id }} لـ{{ $invoice->customer?->name }} «جاهزاً» في قائمة الطلبات، ليُسلَّم بفاتورة جديدة.
                        </p>
                    @endif
                    <p class="text-sm font-medium">لا يمكن التراجع عن الإلغاء.</p>

                    <div class="flex gap-2 *:flex-1">
                        <x-button variant="danger" wire:click="cancel" wire:loading.attr="disabled" wire:target="cancel">تأكيد الإلغاء</x-button>
                        <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
                    </div>
                </div>
            @else
                <x-form.input name="reason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: الوزن كُتب خطأ" autofocus />

                @if (bccomp($invoice->paid, '0', 2) > 0)
                    <fieldset class="flex flex-col gap-3">
                        <legend class="mb-1 font-medium">ردّ <x-money :amount="$invoice->paid" /></legend>

                        @php
                            // An institution's money can stay with it as credit, and does by default.
                            $ways = $invoice->type === \App\Enums\InvoiceType::Institution
                                ? [\App\Livewire\Invoices\Show::TO_CREDIT => 'رصيداً للمؤسسة', 'cash' => 'نقداً', 'transfer' => 'تحويلاً']
                                : ['cash' => 'نقداً', 'transfer' => 'تحويلاً'];
                        @endphp
                        <div @class(['grid gap-2', 'grid-cols-3' => count($ways) === 3, 'grid-cols-2' => count($ways) === 2])>
                            @foreach ($ways as $value => $label)
                                <label class="relative flex cursor-pointer items-center justify-center gap-2 rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                                    <input type="radio" wire:model.live="refundMethod" value="{{ $value }}" class="sr-only">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>

                        @if ($refundMethod === \App\Livewire\Invoices\Show::TO_CREDIT)
                            <p class="text-sm text-ink-muted">لا يخرج نقد: يبقى المبلغ للمؤسسة، ويُخصم مما عليها أو من فاتورتها القادمة.</p>
                        @elseif ($refundMethod === 'cash')
                            <x-form.select name="refundShiftId" label="من درج وردية" wire:model="refundShiftId" hint="الوردية المفتوحة التي يخرج النقد من درجها.">
                                <option value="">اختر...</option>
                                @foreach ($openShifts as $openShift)
                                    <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                                @endforeach
                            </x-form.select>
                        @else
                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-form.select name="transferMethodId" label="تطبيق التحويل" wire:model="transferMethodId">
                                    <option value="">اختر...</option>
                                    @foreach ($transferMethods as $transferMethod)
                                        <option value="{{ $transferMethod->id }}">{{ $transferMethod->name }}</option>
                                    @endforeach
                                </x-form.select>
                                <x-form.input name="reference" label="رقم حوالة الرد" autocomplete="off" ltr />
                            </div>
                        @endif
                    </fieldset>
                @endif

                <div class="flex gap-2 *:flex-1">
                    <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                    <x-button variant="secondary" wire:click="stopCancelling">تراجع</x-button>
                </div>
            @endif
        </form>
    @endif

    @if ($canSendWhatsApp)
        {{-- The institution's copy on WhatsApp: a row of its own, not one more button in the bar below. --}}
        @if ($whatsAppLink !== null)
            <div class="flex">
                {{-- Opens the cashier's own WhatsApp with the message ready: nothing is sent from here. --}}
                <a href="{{ $whatsAppLink }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98] max-sm:w-full">إرسال على واتساب</a>
            </div>
        @else
            <p class="rounded-md bg-warning-soft px-3 py-2 text-sm text-warning-ink">
                رقم جوال المؤسسة لا يصلح لواتساب. عدّله من بيانات المؤسسة في شاشة العملاء لإرسال الفاتورة.
            </p>
        @endif
    @endif

    <x-form.actions>
        @if ($canPay)
            {{-- An institution's invoice still owing: its payment, this invoice first. --}}
            <x-button-link :href="route('institutions.payments.create', ['customer' => $invoice->customer_id, 'invoice' => $invoice->id])">تسجيل دفعة</x-button-link>
        @endif
        <x-button
            variant="secondary"
            x-on:click="$dispatch('print-invoice', { url: '{{ route('invoices.print', $invoice) }}' })"
        >
            {{ $invoice->printed_count === 0 ? 'طباعة' : 'طباعة نسخة' }}
        </x-button>
        <x-button-link :href="route('invoices.index')" variant="secondary">رجوع</x-button-link>
    </x-form.actions>

    {{-- Prints out of sight: the page inside prints itself once loaded. --}}
    <iframe x-ref="printer" title="طباعة الفاتورة" tabindex="-1" aria-hidden="true" class="pointer-events-none fixed start-0 top-0 size-0 border-0 opacity-0"></iframe>
</div>
