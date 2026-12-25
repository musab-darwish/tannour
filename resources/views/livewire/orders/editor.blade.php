@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-2xl flex-col gap-6">
    @if (! $editable)
        {{-- Delivered or cancelled: what it was, and why it is closed. --}}
        <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="closed-title">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="closed-title" class="text-lg font-bold">{{ $order->customer->name }}</h2>
                <x-badge :tone="$order->status->tone()">{{ $order->status->label() }}</x-badge>
            </div>
            <dl class="grid grid-cols-2 gap-x-4 gap-y-2">
                <div>
                    <dt class="text-sm text-ink-muted">الموعد</dt>
                    <dd class="font-medium tabular-nums">{{ $order->deliver_at->translatedFormat('j F Y، H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">الوزن</dt>
                    <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($order->weight_kg) }}</span> كغ</dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">سعر الكيلو</dt>
                    <dd class="font-medium"><x-money :amount="$order->unit_price" /></dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">سجّله</dt>
                    <dd class="font-medium">{{ $order->createdBy->name }}</dd>
                </div>
            </dl>
            @if ($order->invoice)
                {{-- What was handed over, and the invoice it issued. --}}
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 rounded-md bg-success-soft px-3 py-3">
                    <div>
                        <dt class="text-sm text-success-ink">المُسلَّم</dt>
                        <dd class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($order->invoice->items->first()?->quantity) }}</span> كغ</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-success-ink">الفاتورة</dt>
                        <dd class="font-bold">
                            <a href="{{ route('invoices.show', $order->invoice) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">
                                <span class="tabular-nums">{{ $order->invoice->number }}</span>، <x-money :amount="$order->invoice->total" />
                            </a>
                        </dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-sm text-success-ink">سلّمه</dt>
                        <dd class="font-medium">{{ $order->deliveredBy?->name }}، <span class="tabular-nums">{{ $order->delivered_at?->translatedFormat('j F Y، H:i') }}</span></dd>
                    </div>
                    @if ($order->invoice->recipient_name !== null)
                        <div class="col-span-2">
                            <dt class="text-sm text-success-ink">استلمه</dt>
                            <dd class="font-medium">{{ $order->invoice->recipient_name }}</dd>
                        </div>
                    @endif
                </dl>
            @endif
            @if ($order->cancelled_reason)
                <p class="rounded-md bg-danger-soft px-3 py-2 text-sm text-danger-ink">
                    ألغاه {{ $order->cancelledBy?->name }}، <span class="tabular-nums">{{ $order->cancelled_at?->translatedFormat('j F Y، H:i') }}</span>: {{ $order->cancelled_reason }}
                </p>
            @endif
            <p class="text-sm text-ink-muted">الطلب {{ $order->status->label() }}، فلا يتغير.</p>
        </section>

        @include('livewire.partials.order-cancelled-invoices', ['invoices' => $order->invoices])

        <livewire:orders.advance :order="$order" :key="'advance-'.$order->id" />

        <div>
            <x-button-link :href="route('orders.index')" variant="secondary">رجوع إلى الطلبات</x-button-link>
        </div>
    @elseif ($now)
        {{-- Instant delivery: what the invoice will say, before it is issued. --}}
        <section class="flex animate-fade-in flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="now-title" aria-live="polite">
            <h2 id="now-title" class="text-lg font-bold">تسليم فوري إلى {{ $institution->name }}</h2>
            <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
                <div>
                    <dt class="text-sm text-ink-muted">الوزن المُسلَّم</dt>
                    <dd class="text-lg font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($now['weight']) }}</span> كغ</dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">سعر الكيلو</dt>
                    <dd class="font-medium"><x-money :amount="$unitPrice" /></dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">الفاتورة</dt>
                    <dd class="text-lg font-bold"><x-money :amount="$now['total']" /></dd>
                </div>
                <div>
                    <dt class="text-sm text-ink-muted">تستحق في</dt>
                    <dd class="font-medium tabular-nums">{{ $dueDate->translatedFormat('j F Y') }}</dd>
                </div>
            </dl>
            <p class="text-sm text-ink-muted">يُسجَّل الطلب مُسلَّماً الآن، وتصدر فاتورة غير مدفوعة على المؤسسة.</p>
            @if ($noTransferAccounts)
                @include('livewire.partials.no-transfer-accounts')
            @endif
            <x-form.input name="recipientName" label="اسم المستلم (اختياري)" autocomplete="off" maxlength="120" hint="من أخذ الخبز من المؤسسة. إن تُرك فارغاً يُكتب على الفاتورة المطبوعة باليد مع التوقيع." />

            <x-form.actions>
                <x-button wire:click="deliverNow" wire:loading.attr="disabled" wire:target="deliverNow">تأكيد التسليم</x-button>
                <x-button variant="secondary" wire:click="backToForm">تعديل</x-button>
            </x-form.actions>
        </section>
    @else
        @if ($order !== null)
            @include('livewire.partials.order-cancelled-invoices', ['invoices' => $order->invoices])
        @endif

        <form wire:submit="save" class="flex flex-col gap-6" novalidate>
            {{-- The institution --}}
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="institution-title">
                <h2 id="institution-title" class="text-lg font-bold">المؤسسة</h2>

                @if ($institution)
                    <div class="flex animate-fade-in flex-wrap items-center justify-between gap-3 rounded-md bg-wheat-soft px-4 py-3">
                        <p>
                            <span class="font-bold">{{ $institution->name }}</span>
                            <span dir="ltr" class="text-ink-muted tabular-nums">{{ $institution->phone }}</span>
                        </p>
                        @if ($order === null)
                            <x-button variant="ghost" size="sm" wire:click="changeCustomer">تغيير</x-button>
                        @endif
                    </div>

                    {{-- What it owes now, before giving it more. --}}
                    <dl class="grid grid-cols-2 gap-3 rounded-md bg-dough px-3 py-3" aria-live="polite">
                        <div>
                            <dt class="text-sm text-ink-muted">عليها الآن</dt>
                            <dd class="text-lg font-bold"><x-money :amount="$debt['owed']" /></dd>
                        </div>
                        <div>
                            <dt class="text-sm text-ink-muted">منها متأخر</dt>
                            <dd @class(['text-lg font-bold', 'text-danger-ink' => bccomp($debt['overdue'], '0', 2) > 0])>
                                <x-money :amount="$debt['overdue']" />
                                @if ($debt['overdue_invoices'] > 0)
                                    <span class="text-sm font-medium whitespace-nowrap">({{ \App\Support\Arabic::count($debt['overdue_invoices'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }})</span>
                                @endif
                            </dd>
                        </div>
                        @if (bccomp($credit['available'], '0', 2) > 0 || bccomp($credit['pending'], '0', 2) > 0)
                            {{-- Paid ahead or beyond its invoices. What is kept for an order is said apart, as on its payment page: only the rest comes off its next invoice. --}}
                            <div class="col-span-2 border-t border-line pt-2">
                                <dt class="text-sm text-ink-muted">لها رصيد دائن</dt>
                                <dd class="font-bold text-success-ink">
                                    <x-money :amount="$credit['available']" />
                                    @foreach ($creditParts as $part)
                                        <span class="block text-sm font-medium text-ink-muted">{{ $part['lead'] }} @if ($part['amount'] !== null)<x-money :amount="$part['amount']" /> @endif{{ $part['what'] }}</span>
                                    @endforeach
                                    @if (bccomp($credit['pending'], '0', 2) > 0)
                                        <span class="block text-sm font-medium text-warning-ink">و<x-money :amount="$credit['pending']" /> بانتظار التأكيد</span>
                                    @endif
                                </dd>
                            </div>
                        @endif
                        @if ($creditUse !== null)
                            {{-- Its debt limit: what it owes with its other open orders, and what is left for this one. --}}
                            <div class="col-span-2 border-t border-line pt-2">
                                <dt class="text-sm text-ink-muted">حد الدين <x-money :amount="$creditUse['limit']" /></dt>
                                <dd @class(['font-bold', 'text-danger-ink' => bccomp($creditUse['room'], '0', 2) === 0])>
                                    @if (bccomp($creditUse['room'], '0', 2) > 0)
                                        يتسع {{ $order === null ? 'لطلب' : 'لهذا الطلب' }} حتى <x-money :amount="$creditUse['room']" />
                                    @else
                                        بلغت حدها، فلا يتسع لطلب جديد
                                    @endif
                                </dd>
                                <dd class="text-sm text-ink-muted">بعد ما عليها مع طلباتها المفتوحة{{ $order === null ? '' : ' الأخرى' }}{{ bccomp($credit['available'], '0', 2) > 0 ? '، ورصيدها الدائن مطروح منه' : '' }}.</dd>
                            </div>
                        @endif
                    </dl>
                @else
                    <div class="relative flex flex-col gap-2">
                        <x-form.input name="customerSearch" label="ابحث باسم المؤسسة أو جوالها" type="search" autocomplete="off" live />

                        @if ($matches->isNotEmpty())
                            <ul class="flex animate-fade-in flex-col divide-y divide-line rounded-md border border-line" aria-label="نتائج البحث">
                                @foreach ($matches as $match)
                                    <li wire:key="match-{{ $match->id }}">
                                        <button type="button" wire:click="chooseCustomer({{ $match->id }})" class="flex w-full items-center justify-between gap-3 px-4 py-3 text-start transition-colors hover:bg-wheat-soft">
                                            <span class="font-medium">{{ $match->name }}</span>
                                            <span dir="ltr" class="text-sm text-ink-muted tabular-nums">{{ $match->phone }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @elseif (mb_strlen(trim($customerSearch)) >= 2)
                            <p class="text-sm text-ink-muted">لا مؤسسة بهذا الاسم أو الجوال. تُضاف المؤسسات من شاشة العملاء.</p>
                        @endif
                    </div>

                    @error('customer')
                        <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                    @enderror
                @endif
            </section>

            {{-- What, when, at what price --}}
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="order-title">
                <h2 id="order-title" class="text-lg font-bold">الطلب</h2>

                @if ($previous)
                    {{-- A shelter orders the same bread every day: the next order like the last, in one tap. --}}
                    <div class="flex animate-fade-in flex-wrap items-center justify-between gap-3 rounded-md bg-dough px-3 py-3">
                        <p>
                            <span class="block text-sm text-ink-muted">آخر طلب، #<span class="tabular-nums">{{ $previous->id }}</span>، موعده <span class="tabular-nums">{{ $previous->deliver_at->translatedFormat('l j F') }}</span></span>
                            <span class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($previous->weight_kg) }}</span> كغ بـ<x-money :amount="$previous->unit_price" />، الساعة <span class="tabular-nums">{{ $previous->deliver_at->format('H:i') }}</span></span>
                            @if ($previousPriceNow !== null && bccomp($previousPriceNow, $previous->unit_price, 2) !== 0)
                                <span class="block text-sm text-warning-ink">سعر البيع الآن <x-money :amount="$previousPriceNow" />: عدّل السعر إن اتُّفق على غيره.</span>
                            @endif
                        </p>
                        <x-button variant="secondary" size="sm" wire:click="copyPrevious" wire:loading.attr="disabled" wire:target="copyPrevious">مثل الطلب السابق</x-button>
                    </div>
                @endif

                @if ($order === null && $products->count() > 1)
                    <x-form.select name="productId" label="الخبز" wire:model="productId">
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </x-form.select>
                @endif

                <x-form.input name="deliverAt" label="موعد التسليم" type="datetime-local" blur ltr />

                @if ($sameDay->isNotEmpty())
                    {{-- The same order taken twice is easy to miss. --}}
                    <div role="status" class="flex animate-fade-in flex-col gap-1 rounded-md bg-warning-soft px-3 py-3 text-sm text-warning-ink">
                        <p class="font-bold">لها في هذا اليوم {{ \App\Support\Arabic::count($sameDay->count(), 'طلب مفتوح آخر', 'طلبان مفتوحان آخران', 'طلبات مفتوحة أخرى', 'طلباً مفتوحاً آخر') }}:</p>
                        <ul class="flex flex-col gap-0.5">
                            @foreach ($sameDay as $other)
                                <li wire:key="same-day-{{ $other->id }}">
                                    <a href="{{ route('orders.edit', $other) }}" wire:navigate class="font-medium underline-offset-4 hover:underline">الطلب #<span class="tabular-nums">{{ $other->id }}</span></a>:
                                    <span dir="ltr" class="tabular-nums">{{ $trim($other->weight_kg) }}</span> كغ الساعة <span class="tabular-nums">{{ $other->deliver_at->format('H:i') }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p>تأكد أنه ليس الطلب نفسه مرتين.</p>
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-form.input name="weightKg" label="الوزن المطلوب (كغ)" inputmode="decimal" autocomplete="off" blur ltr />
                    <x-form.input name="unitPrice" label="سعر الكيلو المتفق عليه" inputmode="decimal" autocomplete="off" hint="يُقترح من سعر البيع الحالي، ويبقى كما اتُّفق." blur ltr />
                </div>

                <p class="rounded-md bg-dough px-3 py-3" aria-live="polite">
                    <span class="text-sm text-ink-muted">الإجمالي التقريبي</span>
                    <span class="block text-lg font-bold">
                        @if ($estimate !== null)
                            <x-money :amount="$estimate" />
                        @else
                            <span class="font-normal text-ink-muted">—</span>
                        @endif
                    </span>
                    <span class="block text-sm text-ink-muted">الفاتورة تصدر عند التسليم بالوزن المُسلَّم فعلاً.</span>
                </p>

                <x-form.input name="notes" label="ملاحظات (اختياري)" autocomplete="off" placeholder="مثلاً: يُسلَّم عند البوابة الخلفية" />
            </section>

            <x-form.actions>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $order === null ? 'تسجيل الطلب' : 'حفظ التعديل' }}</x-button>
                @if ($order === null)
                    {{-- The institution takes its bread now: order and invoice at once. --}}
                    <x-button variant="secondary" wire:click="reviewNow" wire:loading.attr="disabled" wire:target="reviewNow">تسليم فوري</x-button>
                @endif
                <x-button-link :href="route('orders.index')" variant="secondary">رجوع</x-button-link>
            </x-form.actions>
        </form>

        @if ($order !== null)
            <livewire:orders.advance :order="$order" :key="'advance-'.$order->id" />

            {{-- Cancelling: the order stays, with why; money paid ahead stays the institution's credit. --}}
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="cancel-title">
                <h2 id="cancel-title" class="text-lg font-bold">إلغاء الطلب</h2>
                <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: المؤسسة ألغت الطلب بالهاتف" />

                <x-confirm
                    :title="'إلغاء الطلب #'.$order->id.'؟'"
                    :message="'يبقى الطلب في السجل ملغى بسببه، ولا يُعاد فتحه.'.(bccomp($paidAhead, '0', 2) > 0 ? ' والمدفوع مقدماً ('.\App\Support\Money::display($paidAhead).') يبقى رصيداً لـ'.$order->customer->name.(bccomp($debt['owed'], '0', 2) > 0 ? '، يُخصم في الحال مما عليها، وما زاد من فاتورتها القادمة.' : '، يُخصم من فاتورتها القادمة.') : '')"
                    confirm-label="إلغاء الطلب"
                    cancel-label="تراجع"
                    wire:click="cancel"
                >
                    <x-slot:trigger>
                        <x-button variant="outline-danger" class="max-sm:w-full">إلغاء الطلب</x-button>
                    </x-slot:trigger>
                </x-confirm>
            </section>
        @endif
    @endif
</div>
