{{-- Payments made ahead for the order: taken off its invoice on delivery. --}}
<section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="advance-title">
    <div>
        <h2 id="advance-title" class="text-lg font-bold">دفعة مقدمة</h2>
        <p class="text-sm text-ink-muted">تُخصم من فاتورة الطلب عند التسليم. وإن أُلغي الطلب تبقى رصيداً للمؤسسة.</p>
    </div>

    @if ($advances->isNotEmpty())
        <ul class="flex flex-col divide-y divide-line rounded-md border border-line px-3">
            @foreach ($advances as $advance)
                <li wire:key="advance-{{ $advance->id }}" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                    <span class="font-bold"><x-money :amount="$advance->amount" /></span>
                    <span class="text-sm text-ink-muted">
                        {{ $advance->methodLabel() }}@if ($advance->reference) <span dir="ltr">{{ $advance->reference }}</span>@endif،
                        {{ $advance->receivedBy->name }}، <span class="tabular-nums">{{ $advance->received_at->translatedFormat('j F، H:i') }}</span>
                    </span>
                    <x-badge :tone="$advance->status->tone()">{{ $advance->status->label() }}</x-badge>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($canRecord)
        @if ($reviewing)
            {{-- What will be recorded, before it is. --}}
            <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-wheat-soft p-4" aria-live="polite">
                <p class="leading-relaxed">
                    تُسجَّل دفعة مقدمة <x-money :amount="$amount" class="font-bold" /> من {{ $order->customer->name }} للطلب #{{ $order->id }}،
                    @if ($method === 'transfer')
                        تحويلاً عبر {{ $chosenTransferMethod?->name }} برقم <span dir="ltr" class="font-bold">{{ \App\Services\PaymentService::normalizeReference($reference) }}</span>.
                        @cannot(\App\Enums\Permission::ConfirmTransfers->value)
                            وتبقى بانتظار تأكيد وصولها.
                        @endcannot
                    @else
                        نقداً في درجك.
                    @endif
                </p>
                <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                    <x-button wire:click="record" wire:loading.attr="disabled" wire:target="record">تأكيد الدفعة</x-button>
                    <x-button variant="secondary" wire:click="backToForm">تعديل</x-button>
                </div>
            </div>
        @else
            <form wire:submit="review" class="flex flex-col gap-4" novalidate>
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

                <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                    <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="review">مراجعة الدفعة</x-button>
                </div>
            </form>
        @endif
    @elseif ($advances->isEmpty())
        <p class="text-sm text-ink-muted">لا دفعة مقدمة على هذا الطلب.</p>
    @endif
</section>
