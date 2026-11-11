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
                <dd class="font-medium">{{ $invoice->customer?->name ?? 'زبون عابر' }}</dd>
            </div>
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
                        <td data-label="الكمية"><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal($item->quantity) }}</span> {{ $item->unit->symbol() }}</td>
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
                            <td data-label="الحالة"><x-badge :tone="$payment->status->tone()">{{ $payment->status->label() }}</x-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    <x-form.actions>
        <x-button
            variant="secondary"
            x-on:click="$dispatch('print-invoice', { url: '{{ route('invoices.print', $invoice) }}' })"
        >
            {{ $invoice->printed_count === 0 ? 'طباعة' : 'طباعة نسخة' }}
        </x-button>
        <x-button-link :href="route('invoices.index')" variant="secondary">رجوع إلى الفواتير</x-button-link>
    </x-form.actions>

    {{-- Prints out of sight: the page inside prints itself once loaded. --}}
    <iframe x-ref="printer" title="طباعة الفاتورة" tabindex="-1" aria-hidden="true" class="pointer-events-none fixed start-0 top-0 size-0 border-0 opacity-0"></iframe>
</div>
