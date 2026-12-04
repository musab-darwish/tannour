@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
    $unit = $material->unit->symbol();
@endphp

<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-2xl font-bold">{{ $material->name }}</h2>
            @if (! $material->is_active)
                <x-badge tone="neutral">موقوفة</x-badge>
            @elseif ($low)
                <x-badge tone="danger">تحت الحد</x-badge>
            @else
                <x-badge tone="success">متوفرة</x-badge>
            @endif
        </div>

        <dl @class(['grid grid-cols-2 gap-3', 'sm:grid-cols-3' => $cost !== null])>
            <div>
                <dt class="text-sm text-ink-muted">الرصيد الآن</dt>
                <dd @class(['text-3xl font-bold', 'text-danger-ink' => $low])><span dir="ltr" class="tabular-nums">{{ $trim($balance) }}</span> {{ $unit }}</dd>
            </div>
            <div>
                <dt class="text-sm text-ink-muted">الحد الأدنى</dt>
                <dd class="text-lg font-medium">
                    @if (bccomp($minimum, '0', 3) > 0)
                        <span dir="ltr" class="tabular-nums">{{ $trim($minimum) }}</span> {{ $unit }}
                    @else
                        <span class="text-ink-muted">غير محدد</span>
                    @endif
                </dd>
            </div>
            @if ($cost !== null)
                <div>
                    <dt class="text-sm text-ink-muted">متوسط التكلفة</dt>
                    <dd class="text-lg font-medium">
                        @if ($cost !== '')
                            <span dir="ltr" class="tabular-nums">{{ $trim($cost) }}</span> {{ \App\Support\Money::symbol() }} {{ $material->unit->perLabel() }}
                        @else
                            <span class="text-ink-muted">لم تُشترَ بعد</span>
                        @endif
                    </dd>
                </div>
            @endif
        </dl>
    </section>

    {{-- Spoiled stock: for whoever manages purchases, reviewed before it is final. --}}
    @if ($canManage && bccomp($balance, '0', 3) > 0)
        <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="damage-title">
            <h2 id="damage-title" class="text-lg font-bold">تسجيل تالف</h2>

            @if ($reviewingDamage && $remainingAfter !== null)
                <div class="flex animate-fade-in flex-col gap-3 rounded-md bg-warning-soft p-4 text-warning-ink">
                    <p class="leading-relaxed">
                        سيخرج من المخزن
                        <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($damageQuantity) }}</span> {{ $unit }}</span>
                        من {{ $material->name }} تالفاً ({{ $damageReason }})،
                        ويبقى <span class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($remainingAfter) }}</span> {{ $unit }}</span>.
                    </p>
                    <p class="text-sm font-medium">الحركة لا تُعدَّل ولا تُحذف بعد تسجيلها.</p>

                    <div class="flex gap-2 *:flex-1">
                        <x-button variant="danger" wire:click="writeOff" wire:loading.attr="disabled" wire:target="writeOff">تسجيل التالف</x-button>
                        <x-button variant="secondary" wire:click="backToDamage">رجوع</x-button>
                    </div>
                </div>
            @else
                <form wire:submit="reviewDamage" class="flex flex-col gap-4" novalidate>
                    <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                        <x-form.input name="damageQuantity" :label="'الكمية ('.$unit.')'" inputmode="decimal" autocomplete="off" ltr />
                        <x-form.input name="damageReason" label="السبب" autocomplete="off" placeholder="رطوبة، انسكب، فأر..." />
                    </div>
                    <x-button type="submit" variant="outline-danger" class="sm:w-fit" wire:loading.attr="disabled" wire:target="reviewDamage">مراجعة</x-button>
                </form>
            @endif
        </section>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="movements-title">
        <h2 id="movements-title" class="text-lg font-bold">الحركات</h2>

        @if ($movements->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
                لم تتحرك هذه المادة بعد. تدخل المخزن بالمشتريات أو بالجرد.
            </p>
        @else
            <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="nextPage, previousPage, gotoPage">
                <x-table>
                    <thead>
                        <tr>
                            <th scope="col">الحركة</th>
                            <th scope="col">التاريخ</th>
                            <th scope="col">الكمية</th>
                            <th scope="col">الرصيد بعدها</th>
                            <th scope="col">بواسطة</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($movements as $movement)
                            @php
                                $in = $movement->direction === \App\Enums\StockDirection::In;
                            @endphp
                            <tr wire:key="movement-{{ $movement->id }}" class="transition-colors md:hover:bg-dough/60">
                                <td class="cell-title">
                                    <div class="flex flex-col gap-0.5">
                                        <span>{{ $movement->type->label() }}</span>
                                        @if ($label = $movement->sourceLabel())
                                            @if ($movement->source instanceof \App\Models\FlourDeposit && auth()->user()->can('view', $movement->source))
                                                <a href="{{ route('flour.show', $movement->source) }}" wire:navigate class="text-sm font-normal text-crust underline-offset-4 hover:underline">{{ $label }}</a>
                                            @elseif ($movement->source instanceof \App\Models\Purchase && auth()->user()->can(\App\Enums\Permission::ManagePurchases->value))
                                                <a href="{{ route('purchases.show', $movement->source) }}" wire:navigate class="text-sm font-normal text-crust underline-offset-4 hover:underline">{{ $label }}</a>
                                            @elseif ($movement->source instanceof \App\Models\StockCount && auth()->user()->can('view', $movement->source))
                                                <a href="{{ route('stock-counts.show', $movement->source) }}" wire:navigate class="text-sm font-normal text-crust underline-offset-4 hover:underline">{{ $label }}</a>
                                            @elseif ($movement->source instanceof \App\Models\InitiativeReceipt && auth()->user()->can(\App\Enums\Permission::ManageInitiatives->value))
                                                <a href="{{ route('initiatives.show', $movement->source->initiative_id) }}" wire:navigate class="text-sm font-normal text-crust underline-offset-4 hover:underline">{{ $label }}</a>
                                            @else
                                                <span class="text-sm font-normal text-ink-muted">{{ $label }}</span>
                                            @endif
                                        @endif
                                        @if ($movement->note)
                                            <span class="text-sm font-normal text-ink-muted">{{ $movement->note }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="التاريخ" class="tabular-nums">{{ $movement->created_at->translatedFormat('j F Y، H:i') }}</td>
                                <td data-label="الكمية">
                                    <span @class(['font-bold', 'text-success-ink' => $in, 'text-danger-ink' => ! $in])>
                                        <span dir="ltr" class="tabular-nums">{{ $in ? '+' : '−' }}{{ $trim($movement->quantity) }}</span> {{ $unit }}
                                    </span>
                                </td>
                                <td data-label="الرصيد بعدها"><span><span dir="ltr" class="tabular-nums">{{ $trim(bcadd((string) $movement->balance_after, '0', 3)) }}</span> {{ $unit }}</span></td>
                                <td data-label="بواسطة">{{ $movement->user->name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </div>

            <x-pagination :paginator="$movements" />
        @endif
    </section>

    <div class="flex">
        <x-button-link :href="route('materials.index')" variant="secondary" class="max-sm:w-full">رجوع إلى المخزون</x-button-link>
    </div>
</div>
