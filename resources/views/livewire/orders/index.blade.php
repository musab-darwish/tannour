@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
    // One step forward through the bakery, and one back to undo a mistaken tap. Delivery has its own panel, with its invoice.
    $forward = [
        \App\Enums\OrderStatus::New->value => [\App\Enums\OrderStatus::Preparing, 'بدء التجهيز'],
        \App\Enums\OrderStatus::Preparing->value => [\App\Enums\OrderStatus::Ready, 'جاهز'],
    ];
    $back = [
        \App\Enums\OrderStatus::Preparing->value => \App\Enums\OrderStatus::New,
        \App\Enums\OrderStatus::Ready->value => \App\Enums\OrderStatus::Preparing,
    ];
@endphp

{{-- Refreshes every 30 seconds, except while a delivery is being typed. --}}
<div class="mx-auto flex max-w-4xl flex-col gap-5" @unless ($closed || $deliveringId) wire:poll.30s @endunless>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما تطلبه المؤسسات من خبز، ومتى. الطلب ينتقل من جديد إلى قيد التجهيز إلى جاهز، ثم يُسلَّم بفاتورة.</p>

        @if ($canManage)
            <x-button-link :href="route('orders.create')" class="max-sm:w-full">طلب جديد</x-button-link>
        @endif
    </div>

    <div class="flex gap-2 max-sm:*:flex-1" role="tablist" aria-label="عرض الطلبات">
        <x-button :variant="$closed ? 'secondary' : 'primary'" size="sm" role="tab" :aria-selected="$closed ? 'false' : 'true'" wire:click="$set('show', 'open')">المفتوحة</x-button>
        <x-button :variant="$closed ? 'primary' : 'secondary'" size="sm" role="tab" :aria-selected="$closed ? 'true' : 'false'" wire:click="$set('show', 'closed')">المُسلَّمة والملغاة</x-button>
    </div>

    @if (! $closed)
        @forelse ($groups as $key => $group)
            <section class="flex flex-col gap-3" aria-labelledby="group-{{ $key }}" wire:key="group-{{ $key }}">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <h2 id="group-{{ $key }}" @class(['text-lg font-bold', 'text-danger-ink' => $key === 'late'])>
                        {{ $group['title'] }} <span class="text-ink-muted tabular-nums">({{ $group['orders']->count() }})</span>
                    </h2>
                    {{-- What to bake for institutions that day, to plan the ovens. --}}
                    @php
                        $count = $group['orders']->count();
                        // Arabic counting: طلب واحد، طلبين، 3 طلبات، 11 طلباً.
                        $orders = match (true) {
                            $count === 1 => 'طلب واحد',
                            $count === 2 => 'طلبين',
                            $count <= 10 => $count.' طلبات',
                            default => $count.' طلباً',
                        };
                    @endphp
                    <p class="text-sm text-ink-muted">
                        المجموع <span dir="ltr" class="font-bold text-ink tabular-nums">{{ $trim($group['kilos']) }}</span> كغ
                        في <span class="tabular-nums">{{ $orders }}</span>
                    </p>
                </div>

                <ul class="flex flex-col gap-3">
                    @foreach ($group['orders'] as $order)
                        @php
                            $isLate = $order->deliver_at->isPast();
                        @endphp
                        <li wire:key="order-{{ $order->id }}" class="flex animate-fade-in flex-col gap-3 rounded-lg border border-line bg-surface p-4">
                            <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                                <div class="min-w-0">
                                    <p class="font-bold">{{ $order->customer->name }}</p>
                                    <p class="text-sm text-ink-muted">
                                        طلب #<span class="tabular-nums">{{ $order->id }}</span>،
                                        <span class="tabular-nums">{{ $key === 'today' ? $order->deliver_at->format('H:i') : $order->deliver_at->translatedFormat('l j F، H:i') }}</span>
                                    </p>
                                </div>
                                <span class="flex flex-wrap items-center gap-2">
                                    @if ($isLate)
                                        <x-badge tone="danger">تأخر</x-badge>
                                    @endif
                                    <x-badge :tone="$order->status->tone()">{{ $order->status->label() }}</x-badge>
                                </span>
                            </div>

                            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
                                <div>
                                    <dt class="text-sm text-ink-muted">الوزن</dt>
                                    <dd class="text-lg font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($order->weight_kg) }}</span> كغ</dd>
                                </div>
                                @if ($canManage)
                                    <div>
                                        <dt class="text-sm text-ink-muted">سعر الكيلو</dt>
                                        <dd class="font-medium"><x-money :amount="$order->unit_price" /></dd>
                                    </div>
                                    <div>
                                        <dt class="text-sm text-ink-muted">الإجمالي التقريبي</dt>
                                        <dd class="font-medium"><x-money :amount="$order->estimatedTotal()" /></dd>
                                    </div>
                                @endif
                            </dl>

                            @if ($order->notes)
                                <p class="rounded-md bg-dough px-3 py-2 text-sm">{{ $order->notes }}</p>
                            @endif

                            @if ($canManage && $deliveringId === $order->id)
                                {{-- Delivering: the weight handed over, then what the invoice will say. --}}
                                <div class="flex animate-fade-in flex-col gap-3 rounded-md border border-line bg-dough p-3 sm:p-4" aria-live="polite">
                                    @if (! $reviewingDelivery)
                                        <form wire:submit="reviewDelivery" class="flex flex-col gap-3" novalidate>
                                            <x-form.input name="deliveredKg" label="الوزن المُسلَّم (كغ)" inputmode="decimal" autocomplete="off" :hint="'المطلوب '.$trim($order->weight_kg).' كغ. اكتب ما وُزن وسُلّم فعلاً.'" autofocus ltr />
                                            <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                                                <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="reviewDelivery">مراجعة</x-button>
                                                <x-button variant="ghost" size="sm" wire:click="stopDelivering">تراجع</x-button>
                                            </div>
                                        </form>
                                    @elseif ($review)
                                        @php
                                            $differs = bccomp($review['difference'], '0', 3) !== 0;
                                        @endphp
                                        <p class="font-bold">تسليم الطلب #<span class="tabular-nums">{{ $order->id }}</span> إلى {{ $order->customer->name }}</p>
                                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4">
                                            <div>
                                                <dt class="text-sm text-ink-muted">المطلوب</dt>
                                                <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($order->weight_kg) }}</span> كغ</dd>
                                            </div>
                                            <div>
                                                <dt class="text-sm text-ink-muted">المُسلَّم</dt>
                                                <dd class="text-lg font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($review['weight']) }}</span> كغ</dd>
                                            </div>
                                            <div>
                                                <dt class="text-sm text-ink-muted">الفرق</dt>
                                                <dd @class(['font-bold', 'text-warning-ink' => $differs])>
                                                    @if ($differs)
                                                        <span dir="ltr" class="tabular-nums">{{ (bccomp($review['difference'], '0', 3) > 0 ? '+' : '').$trim($review['difference']) }}</span> كغ
                                                    @else
                                                        لا فرق
                                                    @endif
                                                </dd>
                                            </div>
                                            <div>
                                                <dt class="text-sm text-ink-muted">الفاتورة</dt>
                                                <dd class="text-lg font-bold"><x-money :amount="$review['total']" /></dd>
                                            </div>
                                        </dl>
                                        <p class="text-sm text-ink-muted">
                                            تصدر فاتورة غير مدفوعة على المؤسسة، تستحق في
                                            <span class="tabular-nums">{{ $review['due_date']->translatedFormat('j F Y') }}</span>.
                                        </p>
                                        @if ($review['transfer_accounts'] === 0)
                                            @include('livewire.partials.no-transfer-accounts')
                                        @endif
                                        <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                                            <x-button size="sm" wire:click="deliver" wire:loading.attr="disabled" wire:target="deliver">تأكيد التسليم</x-button>
                                            <x-button variant="secondary" size="sm" wire:click="backToWeight">تعديل الوزن</x-button>
                                        </div>
                                    @endif
                                </div>
                            @elseif ($canMove || $canManage)
                                <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                                    @if ($canManage)
                                        <x-button size="sm" wire:click="startDelivering({{ $order->id }})" wire:loading.attr="disabled" wire:target="startDelivering">تسليم</x-button>
                                    @endif
                                    @if ($canMove && isset($forward[$order->status->value]))
                                        <x-button :variant="$canManage ? 'secondary' : 'primary'" size="sm" wire:click="move({{ $order->id }}, '{{ $forward[$order->status->value][0]->value }}')" wire:loading.attr="disabled" wire:target="move">
                                            {{ $forward[$order->status->value][1] }}
                                        </x-button>
                                    @endif
                                    @if ($canMove && isset($back[$order->status->value]))
                                        <x-button variant="ghost" size="sm" aria-label="إرجاع الطلب #{{ $order->id }} إلى {{ $back[$order->status->value]->label() }}" wire:click="move({{ $order->id }}, '{{ $back[$order->status->value]->value }}')" wire:loading.attr="disabled" wire:target="move">
                                            تراجع
                                        </x-button>
                                    @endif
                                    @if ($canManage)
                                        <x-button-link :href="route('orders.edit', $order)" variant="secondary" size="sm">تعديل</x-button-link>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @empty
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا طلبات مفتوحة.</p>
        @endforelse
    @else
        @if ($finished->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا طلبات مُسلَّمة أو ملغاة بعد.</p>
        @else
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($finished as $order)
                    <li wire:key="finished-{{ $order->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                        <p class="min-w-0">
                            <span class="font-bold">{{ $order->customer->name }}</span>
                            <span class="text-sm text-ink-muted">
                                #<span class="tabular-nums">{{ $order->id }}</span>،
                                <span dir="ltr" class="tabular-nums">{{ $trim($order->weight_kg) }}</span> كغ،
                                <span class="tabular-nums">{{ $order->deliver_at->translatedFormat('j F Y') }}</span>
                            </span>
                        </p>
                        <span class="flex items-center gap-2">
                            @if ($canManage && $order->invoice)
                                <a href="{{ route('invoices.show', $order->invoice) }}" wire:navigate class="text-sm font-medium text-crust underline-offset-4 hover:underline">
                                    الفاتورة <span class="tabular-nums">{{ $order->invoice->number }}</span>
                                </a>
                            @endif
                            <x-badge :tone="$order->status->tone()">{{ $order->status->label() }}</x-badge>
                            @if ($canManage)
                                <x-button-link :href="route('orders.edit', $order)" variant="secondary" size="sm">عرض</x-button-link>
                            @endif
                        </span>
                        @if ($order->cancelled_reason)
                            <p class="basis-full text-sm text-ink-muted">{{ $order->cancelled_reason }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>

            <x-pagination :paginator="$finished" />
        @endif
    @endif
</div>
