{{-- Giving the institution its free credit back: the exception, so folded until asked for. --}}
<section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="refund-title">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 id="refund-title" class="text-lg font-bold">ردّ الرصيد الدائن</h2>
            <p class="text-sm text-ink-muted">
                الرصيد الحر <x-money :amount="$credit['free']" class="font-bold text-ink" />
                @if (bccomp($credit['reserved'], '0', 2) > 0)
                    ، و<x-money :amount="$credit['reserved']" /> محجوز لطلبات لم تُسلَّم (يُلغى الطلب أولاً ليُرد).
                @endif
            </p>
        </div>
        @if (! $open && bccomp($credit['free'], '0', 2) > 0)
            <x-button variant="outline-danger" size="sm" wire:click="start" class="max-sm:w-full">ردّ رصيد</x-button>
        @endif
    </div>

    @if ($open)
        @if ($reviewing)
            {{-- What will happen, before it does. --}}
            <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-danger-soft p-4 text-danger-ink" aria-live="polite">
                <p class="leading-relaxed">
                    يُرد <x-money :amount="$amount" class="font-bold" /> من رصيد {{ $institution->name }}
                    @if ($method === 'transfer')
                        تحويلاً عبر {{ $chosenTransferMethod?->name }} برقم <span dir="ltr" class="font-bold">{{ \App\Services\PaymentService::normalizeReference($reference) }}</span>.
                    @else
                        نقداً من درج وردية {{ $chosenShift?->user->name }}، فينقص النقد المتوقع فيها.
                    @endif
                </p>
                <p class="text-sm">السبب: {{ trim($reason) }}</p>
                <p class="text-sm font-medium">لا يمكن التراجع عن الرد.</p>
                <div class="flex gap-2 *:flex-1">
                    <x-button variant="danger" wire:click="refund" wire:loading.attr="disabled" wire:target="refund">تأكيد الرد</x-button>
                    <x-button variant="secondary" wire:click="backToForm">رجوع</x-button>
                </div>
            </div>
        @else
            <form wire:submit="review" class="flex animate-fade-in flex-col gap-4" novalidate>
                <x-form.input name="amount" label="المبلغ (شيكل)" inputmode="decimal" autocomplete="off" ltr />

                <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="طريقة الرد">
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

                @if ($method === 'transfer')
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-form.select name="transferMethodId" label="تطبيق التحويل" wire:model="transferMethodId">
                            <option value="">اختر...</option>
                            @foreach ($transferMethods as $transferMethod)
                                <option value="{{ $transferMethod->id }}">{{ $transferMethod->name }}</option>
                            @endforeach
                        </x-form.select>
                        <x-form.input name="reference" label="رقم حوالة الرد" autocomplete="off" ltr />
                    </div>
                @else
                    <x-form.select name="refundShiftId" label="من درج وردية" wire:model="refundShiftId" hint="الوردية المفتوحة التي يخرج النقد من درجها.">
                        <option value="">اختر...</option>
                        @foreach ($openShifts as $openShift)
                            <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                        @endforeach
                    </x-form.select>
                @endif

                <x-form.input name="reason" label="سبب الرد" autocomplete="off" placeholder="مثلاً: أُغلق المركز وتوقف عن الطلب" />

                <div class="flex gap-2 *:flex-1">
                    <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="review">مراجعة</x-button>
                    <x-button variant="secondary" wire:click="stop">تراجع</x-button>
                </div>
            </form>
        @endif
    @endif
</section>
