@php
    $owed = $invoices->reduce(fn (string $sum, \App\Models\Invoice $invoice): string => bcadd($sum, (string) $invoice->getAttribute('open'), 2), '0.00');
@endphp

<div class="mx-auto flex max-w-2xl flex-col gap-6">
    {{-- What it owes, invoice by invoice, and what it holds with the bakery. --}}
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="owed-title">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="owed-title" class="text-lg font-bold">
                <a href="{{ route('institutions.statement', $institution) }}" wire:navigate class="underline-offset-4 hover:text-crust hover:underline">{{ $institution->name }}</a>
            </h2>
            <span dir="ltr" class="text-sm text-ink-muted tabular-nums">{{ $institution->phone }}</span>
        </div>

        <dl class="grid grid-cols-2 gap-3 rounded-md bg-dough px-3 py-3">
            <div>
                <dt class="text-sm text-ink-muted">عليها الآن</dt>
                <dd class="text-lg font-bold"><x-money :amount="$owed" /></dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">لها رصيد دائن</dt>
                <dd class="text-lg font-bold text-success-ink">
                    <x-money :amount="$credit['available']" />
                    @if (bccomp($credit['reserved'], '0', 2) > 0)
                        <span class="block text-sm font-medium text-ink-muted">منها <x-money :amount="$credit['reserved']" /> محجوز لطلبات لم تُسلَّم</span>
                    @endif
                    @if (bccomp($credit['pending'], '0', 2) > 0)
                        <span class="block text-sm font-medium text-warning-ink">و<x-money :amount="$credit['pending']" /> بانتظار التأكيد</span>
                    @endif
                </dd>
            </div>
        </dl>

        @if ($invoices->isEmpty())
            <p class="rounded-md border border-dashed border-line px-4 py-4 text-center text-ink-muted">لا فواتير مفتوحة. أي دفعة الآن تصير رصيداً دائناً لها.</p>
        @elseif (! $reviewing)
            <fieldset class="flex flex-col gap-2">
                <legend class="mb-1 font-medium">أي فاتورة تُسدَّد أولاً؟</legend>
                <label class="relative flex cursor-pointer items-center justify-between gap-3 rounded-md border border-line px-3 py-2.5 transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                    <input type="radio" wire:model.live="firstInvoice" value="" class="sr-only">
                    <span class="font-medium">الأقدم أولاً</span>
                    <span class="text-sm text-ink-muted">مقترح</span>
                </label>
                @foreach ($invoices as $invoice)
                    <label wire:key="invoice-{{ $invoice->id }}" class="relative flex cursor-pointer flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-md border border-line px-3 py-2.5 transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                        <input type="radio" wire:model.live="firstInvoice" value="{{ $invoice->id }}" class="sr-only">
                        <span>
                            <span class="font-medium">فاتورة <span class="tabular-nums">{{ $invoice->number }}</span></span>
                            <span class="text-sm text-ink-muted tabular-nums">{{ $invoice->issued_at->translatedFormat('j F') }}</span>
                            @if ($invoice->due_date?->isPast())
                                <x-badge tone="danger">متأخرة</x-badge>
                            @endif
                        </span>
                        <span class="text-sm">
                            بقي <x-money :amount="$invoice->getAttribute('open')" class="font-bold" />
                            <span class="text-ink-muted">من <x-money :amount="$invoice->total" /></span>
                        </span>
                    </label>
                @endforeach
                @error('firstInvoice')
                    <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
                @enderror
            </fieldset>
        @endif
    </section>

    @if ($reviewing && $plan)
        {{-- How the money will be spread, before it is recorded. --}}
        <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="review-title" aria-live="polite">
            <h2 id="review-title" class="text-lg font-bold">مراجعة الدفعة</h2>
            <p class="leading-relaxed">
                تُسجَّل <x-money :amount="$plan['amount']" class="font-bold" /> من {{ $institution->name }}
                @if ($method === 'transfer')
                    تحويلاً عبر {{ $chosenTransferMethod?->name }} برقم <span dir="ltr" class="font-bold">{{ \App\Services\PaymentService::normalizeReference($reference) }}</span>،
                    @if ($confirmsTransfers)
                        مؤكدة.
                    @else
                        وتبقى بانتظار تأكيد وصولها.
                    @endif
                @else
                    نقداً في درجك.
                @endif
            </p>

            <ul class="flex flex-col divide-y divide-line rounded-md border border-line px-3">
                @foreach ($plan['allocations'] as $invoiceId => $share)
                    @php
                        $invoice = $plan['invoices']->firstWhere('id', $invoiceId);
                        $settles = bccomp($share, (string) $invoice->getAttribute('open'), 2) === 0;
                    @endphp
                    <li wire:key="share-{{ $invoiceId }}" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                        <span>فاتورة <span class="tabular-nums">{{ $invoice->number }}</span></span>
                        <span class="flex items-center gap-2">
                            <x-money :amount="$share" class="font-bold" />
                            @if ($settles)
                                <x-badge tone="success">تُسدَّد</x-badge>
                            @else
                                <span class="text-sm text-ink-muted">من <x-money :amount="$invoice->getAttribute('open')" /></span>
                            @endif
                        </span>
                    </li>
                @endforeach
                @if (bccomp($plan['credit'], '0', 2) > 0)
                    <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                        <span>رصيد دائن للمؤسسة</span>
                        <x-money :amount="$plan['credit']" class="font-bold text-success-ink" />
                    </li>
                @endif
            </ul>

            <x-form.actions>
                <x-button wire:click="record" wire:loading.attr="disabled" wire:target="record">تأكيد الدفعة</x-button>
                <x-button variant="secondary" wire:click="backToForm">تعديل</x-button>
            </x-form.actions>
        </section>
    @else
        <form wire:submit="review" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
            <h2 class="text-lg font-bold">الدفعة</h2>

            <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="طريقة الدفع">
                @foreach (['cash' => 'نقداً', 'transfer' => 'تحويلاً'] as $value => $label)
                    <label class="relative flex cursor-pointer items-center justify-center gap-2 rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                        <input type="radio" wire:model.live="method" value="{{ $value }}" class="sr-only">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            @error('method')
                <p role="alert" class="text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror

            <x-form.input name="amount" label="المبلغ (شيكل)" inputmode="decimal" autocomplete="off" ltr />

            @if ($method === 'transfer')
                <div class="grid gap-4 sm:grid-cols-2">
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
                <x-button type="submit" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                <x-button-link :href="ctype_digit($firstInvoice) ? route('invoices.show', (int) $firstInvoice) : route('customers.index')" variant="secondary">رجوع</x-button-link>
            </x-form.actions>
        </form>

        @can(\App\Enums\Permission::RefundCredit->value)
            <livewire:institutions.credit-refund :customer="$institution" :key="'refund-'.$institution->id" />
        @endcan
    @endif
</div>
