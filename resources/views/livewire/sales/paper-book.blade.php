{{--
    The paper book, entered once the internet is back: one page at a time,
    at the time written on it, then the pages already entered in this shift.
--}}
<div class="mx-auto flex max-w-3xl flex-col gap-6">
    @if (! $shift)
        <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-warning-soft px-4 py-3 text-warning-ink">
            <div>
                <p class="font-medium">مبيعات الدفتر تدخل ورديتك المفتوحة، ولا وردية مفتوحة لك.</p>
                <p class="mt-1 text-sm">إن بدأتَ البيع والإنترنت مقطوع، فاختر «بدأتُ البيع قبل الآن» عند فتحها، واكتب ساعة بدئك.</p>
            </div>
            <x-button-link :href="route('shift')" variant="secondary" size="sm">الوردية</x-button-link>
        </div>
    @else
        <p class="text-ink-muted">
            انقطع الإنترنت وكتبتَ المبيعات في الدفتر؟ أدخل كل ورقة بساعتها كما كُتبت، فتدخل ورديتك المفتوحة منذ
            <span class="font-medium text-ink tabular-nums">{{ $shift->opened_at->translatedFormat('l j F، H:i') }}</span>
            بسعر وقتها، وتُحسب في مطابقة الخبز في مكانها.
        </p>

        @if ($shift->isLeftOver())
            {{-- Its cash is in this drawer already, so the book goes in; new cash waits for the close. --}}
            <p role="note" class="rounded-md bg-warning-soft px-3 py-2.5 text-sm text-warning-ink">
                ورديتك مفتوحة منذ يوم سابق. أدخل الدفتر كله فيها، كل ورقة بيومها، ثم أغلقها بعدّ النقد قبل أي بيع نقدي جديد: بعد إغلاقها لا يدخلها الدفتر.
            </p>
        @endif

        {{-- Escape withdraws the unusual-weight question, as at the counter. --}}
        <form wire:submit="save" x-on:keydown.escape="$wire.confirmingWeight && $wire.cancelWeight()" class="flex flex-col gap-6" novalidate>
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="page-title">
                <h2 id="page-title" class="text-lg font-bold">ورقة من الدفتر</h2>

                @if ($days !== [])
                    {{-- The same hour has come more than once since the shift opened. --}}
                    <x-form.select name="day" label="يوم الورقة" wire:model.live="day" :hint="$moment ? 'تُسجَّل بتاريخ '.$moment->translatedFormat('l j F، H:i').'.' : 'يبقى للأوراق التالية حتى تغيّره. وما بيع بعد منتصف الليل يتبع اليوم الذي بدأ قبله.'">
                        <option value="">اختر...</option>
                        @foreach ($days as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-form.select>
                @endif

                @if ($laterPage)
                    <p role="status" class="animate-fade-in rounded-md bg-warning-soft px-3 py-2.5 text-sm text-warning-ink">
                        هذه الورقة أقدم من الورقة {{ $laterPage->paper_reference }} التي قبلها ({{ $laterPage->issued_at->translatedFormat('l j F، H:i') }}). راجع اليوم والساعة.
                    </p>
                @endif

                <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                    <x-form.input name="page" label="رقم الورقة" inputmode="numeric" autocomplete="off" ltr />
                    <x-form.input name="time" label="الساعة" type="time" blur ltr />
                    <div class="col-span-2 sm:col-span-1">
                        <x-form.input name="quantity" label="الوزن (كغ)" inputmode="decimal" autocomplete="off" blur ltr />
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3" role="radiogroup" aria-label="طريقة الدفع">
                    @foreach (\App\Enums\PaymentMethod::cases() as $option)
                        <label class="relative flex cursor-pointer items-center justify-center gap-2 rounded-lg border-2 border-line px-3 py-3 font-bold transition-colors has-checked:border-crust has-checked:bg-wheat-soft">
                            <input type="radio" wire:model.live="method" value="{{ $option->value }}" class="sr-only">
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

                        <x-form.input name="reference" label="رقم الحوالة" autocomplete="off" hint="كما كُتب في الدفتر. تأكد من وصولها في تطبيق البنك." ltr />
                    </div>
                @endif

                <p class="rounded-md bg-dough px-3 py-3" aria-live="polite">
                    <span class="text-sm text-ink-muted">المبلغ بسعر وقتها</span>
                    <span class="block text-lg font-bold">
                        @if ($quote !== null)
                            <x-money :amount="$quote" />
                        @else
                            <span class="font-normal text-ink-muted">—</span>
                        @endif
                    </span>
                </p>
            </section>

            @if ($confirmingWeight)
                <div role="alertdialog" aria-labelledby="unusual-weight" class="flex animate-fade-in flex-col gap-3 rounded-md bg-warning-soft p-3 text-warning-ink">
                    <p id="unusual-weight" class="font-medium">
                        الوزن <span dir="ltr" class="font-bold">{{ \App\Support\Numbers::trimDecimal($quantity) }}</span> كغ أكبر من المعتاد
                        (<span dir="ltr">{{ \App\Support\Numbers::trimDecimal($unusualWeight) }}</span> كغ). هل هو كذلك في الورقة؟
                    </p>
                    <div class="flex gap-2 *:flex-1">
                        <x-button wire:click="confirmWeight">نعم، أدخلها</x-button>
                        <x-button variant="secondary" wire:click="cancelWeight">تعديل الوزن</x-button>
                    </div>
                </div>
            @endif

            <x-form.actions>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">إدخال الورقة</x-button>
                <x-button-link :href="route('sell')" variant="secondary">رجوع إلى البيع</x-button-link>
            </x-form.actions>
        </form>

        @if ($entered->isNotEmpty())
            <section class="flex flex-col gap-3" aria-labelledby="entered-title">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="entered-title" class="text-lg font-bold">ما أُدخل من الدفتر في هذه الوردية</h2>
                    <p class="text-ink-muted">
                        {{ \App\Support\Arabic::count($entered->count(), 'ورقة واحدة', 'ورقتان', 'أوراق', 'ورقة') }}، مجموعها <x-money :amount="$enteredTotal" class="font-bold text-ink" />
                    </p>
                </div>

                <x-table>
                    <thead>
                        <tr>
                            <th scope="col">الورقة</th>
                            <th scope="col">الساعة</th>
                            <th scope="col">الوزن</th>
                            <th scope="col">المبلغ</th>
                            <th scope="col">الدفع</th>
                            <th scope="col">الفاتورة</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entered as $invoice)
                            <tr wire:key="paper-{{ $invoice->id }}" @class(['animate-fade-in' => $invoice->wasRecentlyCreated])>
                                <td class="cell-title" data-label="الورقة"><span class="tabular-nums">{{ $invoice->paper_reference }}</span></td>
                                <td data-label="الساعة"><span class="tabular-nums">{{ $days !== [] ? $invoice->issued_at->translatedFormat('l j F، H:i') : $invoice->issued_at->format('H:i') }}</span></td>
                                <td data-label="الوزن"><span><span dir="ltr" class="tabular-nums">{{ \App\Support\Numbers::trimDecimal((string) $invoice->items->first()?->quantity) }}</span> كغ</span></td>
                                <td data-label="المبلغ"><x-money :amount="$invoice->total" /></td>
                                <td data-label="الدفع">{{ $invoice->payments->first()?->methodLabel() }}</td>
                                <td data-label="الفاتورة">
                                    <a href="{{ route('invoices.show', $invoice) }}" wire:navigate class="text-crust tabular-nums underline-offset-4 hover:underline">{{ $invoice->number }}</a>
                                    @if ($invoice->isCancelled())
                                        <x-badge tone="danger">ملغاة</x-badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </section>
        @endif
    @endif
</div>
