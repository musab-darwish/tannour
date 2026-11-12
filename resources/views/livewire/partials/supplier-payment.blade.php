{{--
    The payment form of PaysSuppliers: how much and from where, then a
    review that says exactly what will happen and which bills it settles.
    Shown while $paying; the page itself places the button that opens it.
--}}
@if ($canPay && $paying)
    <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="pay-title">
        <h2 id="pay-title" class="text-lg font-bold">دفعة للمورد {{ $paySupplier->name }}</h2>

        @if ($reviewingPayment)
            <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-wheat-soft p-4">
                <p class="leading-relaxed">
                    سيُدفع <x-money :amount="$payAmount" class="font-bold" /> للمورد {{ $paySupplier->name }}
                    @if ($payMethodEnum === \App\Enums\SupplierPaymentMethod::DrawerCash)
                        نقداً من درج وردية {{ $payShift?->user->name }}، فينقص النقد المتوقع فيها.
                    @elseif ($payMethodEnum === \App\Enums\SupplierPaymentMethod::Transfer)
                        تحويلاً برقم <span dir="ltr" class="font-bold">{{ $normalizedReference }}</span>.
                    @else
                        نقداً من خارج الدرج.
                    @endif
                </p>

                <div>
                    <p class="text-sm font-medium">تُسدَّد بها:</p>
                    <ul class="mt-1 flex flex-col gap-1">
                        @foreach ($payPlan as ['purchase' => $planned, 'amount' => $share, 'settles' => $settles])
                            <li class="flex flex-wrap items-baseline justify-between gap-x-3">
                                <span>مشتريات {{ $planned->number }} <span class="text-sm text-ink-muted">({{ $planned->purchased_on->translatedFormat('j F') }})</span></span>
                                <span>
                                    <x-money :amount="$share" class="font-bold" />
                                    <span class="text-sm">{{ $settles ? 'كاملة' : 'جزء، ويبقى عليها '.\App\Support\Money::display(bcsub($planned->due(), $share, 2)) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <p class="text-sm font-medium">الدفعة لا تُعدَّل ولا تُحذف بعد تسجيلها.</p>

                <div class="flex gap-2 *:flex-1">
                    <x-button wire:click="pay" wire:loading.attr="disabled" wire:target="pay">تأكيد الدفع</x-button>
                    <x-button variant="secondary" wire:click="backToPayment">رجوع</x-button>
                </div>
            </div>
        @else
            <form wire:submit="reviewPayment" class="flex flex-col gap-4" novalidate>
                <x-form.input name="payAmount" label="المبلغ" inputmode="decimal" autocomplete="off" :hint="'المستحق '.\App\Support\Money::display($payDue)" ltr />

                <fieldset class="flex flex-col gap-2">
                    <legend class="mb-1 font-medium">من أين</legend>
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach ($payMethods as $method)
                            <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 text-center font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                                <input type="radio" wire:model.live="payMethod" value="{{ $method->value }}" class="sr-only">
                                {{ $method->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('payMethod')
                        <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                    @enderror
                </fieldset>

                @if ($payMethod === \App\Enums\SupplierPaymentMethod::DrawerCash->value)
                    <x-form.select name="payShiftId" label="من درج وردية" wire:model="payShiftId" hint="الوردية المفتوحة اليوم التي يخرج النقد من درجها.">
                        <option value="">اختر...</option>
                        @foreach ($openShifts as $openShift)
                            <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                        @endforeach
                    </x-form.select>
                @elseif ($payMethod === \App\Enums\SupplierPaymentMethod::Transfer->value)
                    <x-form.input name="payReference" label="رقم الحوالة" autocomplete="off" ltr />
                @endif

                <x-form.input name="payNote" label="ملاحظة (اختياري)" autocomplete="off" />

                <div class="flex gap-2 *:flex-1">
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="reviewPayment">مراجعة</x-button>
                    <x-button variant="secondary" wire:click="stopPaying">تراجع</x-button>
                </div>
            </form>
        @endif
    </section>
@endif
