@php
    // Positive: it owes. Negative: it has credit.
    $standing = fn (string $balance): array => bccomp($balance, '0', 2) > 0
        ? ['عليها', $balance, 'text-danger-ink']
        : (bccomp($balance, '0', 2) < 0 ? ['لها', bcmul($balance, '-1', 2), 'text-success-ink'] : ['', '0.00', 'text-ink']);
@endphp

<div class="mx-auto flex max-w-4xl flex-col gap-5" x-data x-on:print-receipt.window="$refs.printer.src = $event.detail.url + '?at=' + Date.now()">
    {{-- Where it stands now. --}}
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-2xl font-bold">{{ $institution->name }}</h2>
                <a href="tel:{{ $institution->phone }}" dir="ltr" class="text-sm text-crust tabular-nums underline-offset-4 hover:underline">{{ $institution->phone }}</a>
            </div>
            @unless ($institution->is_active)
                <x-badge tone="neutral">مؤرشفة</x-badge>
            @endunless
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div>
                <dt class="text-sm text-ink-muted">عليها الآن</dt>
                <dd><x-money :amount="$debt['owed']" :class="bccomp($debt['owed'], '0', 2) > 0 ? 'text-2xl font-bold text-danger-ink' : 'text-2xl font-bold'" /></dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">منها متأخر</dt>
                <dd @class(['text-lg font-bold', 'text-danger-ink' => bccomp($debt['overdue'], '0', 2) > 0])>
                    <x-money :amount="$debt['overdue']" />
                    @if ($debt['overdue_invoices'] > 0)
                        <span class="text-sm font-medium">({{ \App\Support\Arabic::count($debt['overdue_invoices'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }})</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">لها رصيد دائن</dt>
                <dd class="text-lg font-bold text-success-ink">
                    <x-money :amount="$credit['available']" />
                    @if (bccomp($credit['reserved'], '0', 2) > 0)
                        <span class="block text-sm font-medium text-ink-muted">منها <x-money :amount="$credit['reserved']" /> محجوز لطلبات لم تُسلَّم</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">بانتظار التأكيد</dt>
                <dd @class(['text-lg font-bold', 'text-warning-ink' => bccomp($waiting, '0', 2) > 0])>
                    <x-money :amount="$waiting" />
                </dd>
            </div>
        </dl>

        <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
            @if ($canPay)
                <x-button-link :href="route('institutions.payments.create', $institution)" size="sm">دفعة</x-button-link>
            @endif
            {{-- A new tab, not a navigation: the printed page prints itself. --}}
            <a href="{{ route('institutions.statement.print', ['customer' => $institution, 'from' => $from, 'to' => $to]) }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-3 py-2 text-sm font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98]">طباعة الكشف</a>
            @if ($whatsAppLink !== null)
                {{-- Opens the cashier's own WhatsApp with what it owes: nothing is sent from here. --}}
                <a href="{{ $whatsAppLink }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-3 py-2 text-sm font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98]">تذكير على واتساب</a>
            @endif
        </div>

        @if (bccomp($debt['owed'], '0', 2) > 0 && ! $phoneUsable && ! \App\Support\DemoMode::on())
            <p class="text-sm text-ink-muted">رقم جوال المؤسسة لا يصلح لواتساب. عدّله من بيانات المؤسسة في شاشة العملاء لإرسال تذكير.</p>
        @endif
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="statement-title">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 id="statement-title" class="text-lg font-bold">كشف الحساب</h2>
            <div class="grid grid-cols-2 gap-3 max-sm:w-full">
                <x-form.input name="from" label="من" type="date" live compact ltr />
                <x-form.input name="to" label="إلى" type="date" live compact ltr />
            </div>
        </div>

        <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="from, to">
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">البيان</th>
                        <th scope="col">التاريخ</th>
                        <th scope="col">فواتير ومردود</th>
                        <th scope="col">دفعات</th>
                        <th scope="col">الرصيد بعدها</th>
                    </tr>
                </thead>
                <tbody>
                    @php [$label, $amount, $tone] = $standing($statement['opening']); @endphp
                    <tr class="bg-dough/60">
                        <td class="cell-title">الرصيد المنقول</td>
                        <td data-label="التاريخ" class="tabular-nums">قبل {{ $period['from']->translatedFormat('j F Y') }}</td>
                        <td data-label="فواتير ومردود" class="text-ink-muted">—</td>
                        <td data-label="دفعات" class="text-ink-muted">—</td>
                        <td data-label="الرصيد بعدها" @class(['font-bold', $tone])>{{ $label }} <x-money :amount="$amount" /></td>
                    </tr>

                    @forelse ($statement['entries'] as $entry)
                        @php [$label, $amount, $tone] = $standing($entry['balance']); @endphp
                        <tr wire:key="{{ $entry['kind'] }}-{{ $entry['invoice']?->id ?? $entry['payment']?->id }}" @class(['transition-colors md:hover:bg-dough/60', 'text-ink-muted' => ! $entry['counted']])>
                            <td class="cell-title">
                                <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                    @if ($entry['kind'] === 'invoice')
                                        <a href="{{ route('invoices.show', $entry['invoice']) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">فاتورة <span class="tabular-nums">{{ $entry['invoice']->number }}</span></a>
                                        @if ($entry['invoice']->isCancelled())
                                            <x-badge tone="neutral">ملغاة، لا تُحسب</x-badge>
                                        @elseif ($entry['invoice']->due_date && in_array($entry['invoice']->status, [\App\Enums\InvoiceStatus::Unpaid, \App\Enums\InvoiceStatus::PartiallyPaid], true))
                                            <span class="text-sm font-normal text-ink-muted">تستحق <span class="tabular-nums">{{ $entry['invoice']->due_date->translatedFormat('j F') }}</span></span>
                                            @if ($entry['invoice']->due_date->isPast() && ! $entry['invoice']->due_date->isToday())
                                                <x-badge tone="danger">متأخرة</x-badge>
                                            @endif
                                        @endif
                                    @elseif ($entry['kind'] === 'payment')
                                        <span>دفعة: {{ $entry['payment']->methodLabel() }}</span>
                                        @if ($entry['payment']->reference)
                                            <span dir="ltr" class="text-sm font-normal text-ink-muted">{{ $entry['payment']->reference }}</span>
                                        @endif
                                        @if ($entry['counted'])
                                            {{-- Proof for the institution's accountant: only once the money is here. --}}
                                            <button type="button" class="py-1 text-sm font-normal text-crust underline-offset-4 hover:underline" x-on:click="$dispatch('print-receipt', { url: '{{ route('institutions.payments.receipt', $entry['payment']) }}' })">طباعة إيصال</button>
                                        @else
                                            <x-badge tone="warning">بانتظار التأكيد، لا تُحسب</x-badge>
                                        @endif
                                    @else
                                        <span>ردّ لها: {{ $entry['payment']->methodLabel() }}</span>
                                        @if ($entry['payment']->note)
                                            <span class="text-sm font-normal text-ink-muted">{{ $entry['payment']->note }}</span>
                                        @endif
                                    @endif
                                </div>
                            </td>
                            <td data-label="التاريخ" class="tabular-nums">{{ $entry['at']->translatedFormat('j F Y') }}</td>
                            <td data-label="فواتير ومردود">
                                @if (bccomp($entry['charge'], '0', 2) > 0)
                                    <x-money :amount="$entry['charge']" :class="$entry['counted'] ? '' : 'line-through'" />
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td data-label="دفعات">
                                @if (bccomp($entry['paid'], '0', 2) > 0)
                                    <x-money :amount="$entry['paid']" />
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td data-label="الرصيد بعدها" @class(['font-bold', $tone])>{{ $label }} <x-money :amount="$amount" /></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-6 text-center text-ink-muted">لا فواتير ولا دفعات في هذه الفترة.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-table>
        </div>
    </section>

    {{-- Prints a payment receipt out of sight: the page inside prints itself once loaded. --}}
    <iframe x-ref="printer" title="طباعة الإيصال" tabindex="-1" aria-hidden="true" class="pointer-events-none fixed start-0 top-0 size-0 border-0 opacity-0"></iframe>
</div>
