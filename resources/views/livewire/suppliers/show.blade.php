<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-2xl font-bold">{{ $supplier->name }}</h2>
                @if ($supplier->phone)
                    <a href="tel:{{ $supplier->phone }}" dir="ltr" class="text-sm text-crust tabular-nums underline-offset-4 hover:underline">{{ $supplier->phone }}</a>
                @endif
            </div>
            @unless ($supplier->is_active)
                <x-badge tone="neutral">مؤرشف</x-badge>
            @endunless
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-ink-muted">اشترينا منه</dt>
                <dd class="text-lg font-medium"><x-money :amount="$bought" /></dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">دفعنا له</dt>
                <dd class="text-lg font-medium"><x-money :amount="$paidTotal" /></dd>
            </div>
            <div class="col-span-2 sm:col-span-1">
                <dt class="text-sm text-ink-muted">المستحق له الآن</dt>
                <dd><x-money :amount="$payDue" :class="bccomp($payDue, '0', 2) > 0 ? 'text-3xl font-bold text-danger-ink' : 'text-3xl font-bold'" /></dd>
            </div>
        </dl>
    </section>

    @include('livewire.partials.supplier-payment')

    @if ($canPay && ! $paying)
        <div class="flex">
            <x-button wire:click="startPaying" class="max-sm:w-full">دفعة للمورد</x-button>
        </div>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="statement-title">
        <h2 id="statement-title" class="text-lg font-bold">كشف الحساب</h2>

        @if ($entries->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
                لا مشتريات ولا دفعات بعد مع هذا المورد.
            </p>
        @else
            <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="nextPage, previousPage, gotoPage">
                <x-table>
                    <thead>
                        <tr>
                            <th scope="col">البيان</th>
                            <th scope="col">التاريخ</th>
                            <th scope="col">مشتريات</th>
                            <th scope="col">دفعات</th>
                            <th scope="col">المستحق بعدها</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            @if ($entry->kind === 'purchase' && ($purchase = $purchases->get($entry->id)))
                                <tr wire:key="purchase-{{ $entry->id }}" class="transition-colors md:hover:bg-dough/60">
                                    <td class="cell-title">
                                        <div class="flex flex-wrap items-baseline gap-x-2">
                                            <a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">مشتريات {{ $purchase->number }}</a>
                                            @if ($purchase->supplier_reference)
                                                <span dir="ltr" class="text-sm font-normal text-ink-muted">{{ $purchase->supplier_reference }}</span>
                                            @endif
                                            <x-badge :tone="$purchase->status->tone()">{{ $purchase->status->label() }}</x-badge>
                                        </div>
                                    </td>
                                    <td data-label="التاريخ" class="tabular-nums">{{ $purchase->purchased_on->translatedFormat('j F Y') }}</td>
                                    <td data-label="مشتريات" class="font-medium"><x-money :amount="$purchase->total" /></td>
                                    <td data-label="دفعات" class="text-ink-muted">—</td>
                                    <td data-label="المستحق بعدها" class="font-bold"><x-money :amount="bcadd((string) $entry->balance, '0', 2)" /></td>
                                </tr>
                            @elseif ($entry->kind === 'payment' && ($payment = $supplierPayments->get($entry->id)))
                                <tr wire:key="payment-{{ $entry->id }}" class="transition-colors md:hover:bg-dough/60">
                                    <td class="cell-title">
                                        <div class="flex flex-col gap-0.5">
                                            <span>دفعة: {{ $payment->methodLabel() }}</span>
                                            <span class="text-sm font-normal text-ink-muted">
                                                عن {{ $payment->allocations->map(fn ($allocation) => 'مشتريات '.$allocation->purchase->number)->implode('، ') }}
                                            </span>
                                            @if ($payment->note)
                                                <span class="text-sm font-normal text-ink-muted">{{ $payment->note }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td data-label="التاريخ" class="tabular-nums">{{ $payment->paid_at->translatedFormat('j F Y، H:i') }}</td>
                                    <td data-label="مشتريات" class="text-ink-muted">—</td>
                                    <td data-label="دفعات" class="font-medium text-success-ink"><x-money :amount="$payment->amount" /></td>
                                    <td data-label="المستحق بعدها" class="font-bold"><x-money :amount="bcadd((string) $entry->balance, '0', 2)" /></td>
                                </tr>
                            @elseif ($entry->kind === 'cancellation' && ($purchase = $purchases->get($entry->id)))
                                <tr wire:key="cancellation-{{ $entry->id }}" class="transition-colors md:hover:bg-dough/60">
                                    <td class="cell-title">
                                        <div class="flex flex-col gap-0.5">
                                            <span class="text-danger-ink">إلغاء <a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="underline-offset-4 hover:underline">مشتريات {{ $purchase->number }}</a></span>
                                            <span class="text-sm font-normal text-ink-muted">{{ $purchase->cancelledBy?->name }}: {{ $purchase->cancelled_reason }}</span>
                                        </div>
                                    </td>
                                    <td data-label="التاريخ" class="tabular-nums">{{ $purchase->cancelled_at->translatedFormat('j F Y، H:i') }}</td>
                                    <td data-label="مشتريات" class="font-medium text-danger-ink"><x-money :amount="'-'.$purchase->total" /></td>
                                    <td data-label="دفعات" class="text-ink-muted">—</td>
                                    <td data-label="المستحق بعدها" class="font-bold"><x-money :amount="bcadd((string) $entry->balance, '0', 2)" /></td>
                                </tr>
                            @elseif ($entry->kind === 'refund' && ($refund = $refunds->get($entry->id)))
                                <tr wire:key="refund-{{ $entry->id }}" class="transition-colors md:hover:bg-dough/60">
                                    <td class="cell-title">
                                        <div class="flex flex-col gap-0.5">
                                            <span>ردّه المورد: {{ $refund->methodLabel() }}</span>
                                            <span class="text-sm font-normal text-ink-muted">عن إلغاء مشتريات {{ $refund->purchase->number }}</span>
                                        </div>
                                    </td>
                                    <td data-label="التاريخ" class="tabular-nums">{{ $refund->received_at->translatedFormat('j F Y، H:i') }}</td>
                                    <td data-label="مشتريات" class="text-ink-muted">—</td>
                                    <td data-label="دفعات" class="font-medium text-danger-ink"><x-money :amount="'-'.$refund->amount" /></td>
                                    <td data-label="المستحق بعدها" class="font-bold"><x-money :amount="bcadd((string) $entry->balance, '0', 2)" /></td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </x-table>
            </div>

            <x-pagination :paginator="$entries" />

            <p class="text-sm text-ink-muted">المستحق بالسالب: المورد مدين للمخبز (دفعنا أكثر مما علينا، كفاتورة أُلغيت بعد دفعها) حتى يردّه.</p>
        @endif
    </section>

    <div class="flex">
        <x-button-link :href="route('suppliers.index')" variant="secondary" class="max-sm:w-full">رجوع إلى الموردين</x-button-link>
    </div>
</div>
