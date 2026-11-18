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
            @if ($order->cancelled_reason)
                <p class="rounded-md bg-danger-soft px-3 py-2 text-sm text-danger-ink">
                    ألغاه {{ $order->cancelledBy?->name }}، <span class="tabular-nums">{{ $order->cancelled_at?->translatedFormat('j F Y، H:i') }}</span>: {{ $order->cancelled_reason }}
                </p>
            @endif
            <p class="text-sm text-ink-muted">الطلب {{ $order->status->label() }}، فلا يتغير.</p>
        </section>

        <div>
            <x-button-link :href="route('orders.index')" variant="secondary">رجوع إلى الطلبات</x-button-link>
        </div>
    @else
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

                    {{-- In place of a debt limit: what it owes now, before giving it more. --}}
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
                                    <span class="text-sm font-medium">(<span class="tabular-nums">{{ $debt['overdue_invoices'] }}</span> فاتورة)</span>
                                @endif
                            </dd>
                        </div>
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

                @if ($order === null && $products->count() > 1)
                    <x-form.select name="productId" label="الخبز" wire:model="productId">
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </x-form.select>
                @endif

                <x-form.input name="deliverAt" label="موعد التسليم" type="datetime-local" ltr />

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
                <x-button-link :href="route('orders.index')" variant="secondary">رجوع</x-button-link>
            </x-form.actions>
        </form>

        @if ($order !== null)
            {{-- Cancelling: the order stays, with why. --}}
            <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="cancel-title">
                <h2 id="cancel-title" class="text-lg font-bold">إلغاء الطلب</h2>
                <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: المؤسسة ألغت الطلب بالهاتف" />

                <x-confirm
                    :title="'إلغاء الطلب #'.$order->id.'؟'"
                    message="يبقى الطلب في السجل ملغى بسببه، ولا يُعاد فتحه."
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
