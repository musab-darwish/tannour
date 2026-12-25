@php
    $trim = fn (?string $kg): string => \App\Support\Numbers::trimDecimal((string) $kg);
@endphp

<div class="mx-auto flex max-w-6xl flex-col gap-5">
    <x-flour.held :held="$held" />

    <section class="grid grid-cols-2 gap-3 rounded-lg border border-line bg-surface p-4 md:grid-cols-[minmax(0,1fr)_auto_auto] md:items-end" aria-label="بحث وتصفية">
        <div class="relative col-span-2 md:col-span-1">
            <label for="search" class="mb-2 block text-sm font-medium">بحث</label>
            <input
                id="search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="رقم الإيصال أو جوال الزبون أو اسمه"
                autocomplete="off"
                dir="auto"
                class="w-full rounded-md border border-line bg-surface px-3 py-2.5 transition-[border-color,box-shadow] duration-150 placeholder:text-ink-muted/50 hover:border-ink-muted/40 focus:border-crust focus:ring-3 focus:ring-crust/20 focus:outline-none"
            >
        </div>

        <x-form.select name="status" label="الحالة" wire:model.live="status" :disabled="$staleOnly" class="disabled:opacity-50">
            <option value="active">{{ \App\Enums\FlourDepositStatus::Active->label() }}</option>
            <option value="all">الكل</option>
            @foreach ($statuses as $option)
                @continue($option === \App\Enums\FlourDepositStatus::Active)
                <option value="{{ $option->value }}">{{ $option->label() }}</option>
            @endforeach
        </x-form.select>

        <label class="relative flex cursor-pointer items-center gap-2 self-end rounded-md border border-line px-3 py-2.5 font-medium transition-colors has-checked:border-warning has-checked:bg-warning-soft has-checked:text-warning-ink">
            <input type="checkbox" wire:model.live="staleOnly" class="size-4 accent-crust">
            الراكدة فقط
        </label>
    </section>

    <p class="text-ink-muted" aria-live="polite">
        الإيصالات الفعّالة <span class="font-medium text-ink tabular-nums">{{ $activeCount }}</span>،
        وأرصدتها <span class="font-medium text-ink"><span dir="ltr" class="tabular-nums">{{ $trim($breadOwed) }}</span> كغ خبز</span>.
        الراكد: لم يُسحب منه منذ {{ \App\Support\Arabic::count((int) $staleDays, 'يوم واحد', 'يومين', 'أيام', 'يوماً') }}.
    </p>

    <div class="transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="search, status, staleOnly, nextPage, previousPage, gotoPage">
        @if ($deposits->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
                <p class="text-lg font-bold">{{ $filtering ? 'لا نتائج' : 'لا إيداعات فعّالة' }}</p>
                <p class="mt-1 text-ink-muted">
                    {{ $staleOnly ? 'لا أرصدة راكدة. كل الزبائن يسحبون.' : ($filtering ? 'جرّب بحثاً أو حالة أخرى.' : 'تظهر هنا الإيصالات بعد دفع أجرتها.') }}
                </p>
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الإيصال</th>
                        <th scope="col">الطحين</th>
                        <th scope="col">رصيد الخبز</th>
                        <th scope="col">آخر سحب</th>
                        <th scope="col">الحالة</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($deposits as $deposit)
                        @php
                            $lastActivity = $deposit->lastActivityAt();
                            $stale = $deposit->isActive() && $lastActivity !== null && $lastActivity->lt($staleSince);
                        @endphp
                        <tr wire:key="deposit-{{ $deposit->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => in_array($deposit->status, [\App\Enums\FlourDepositStatus::Cancelled, \App\Enums\FlourDepositStatus::Rejected], true)])>
                            <td class="cell-title">
                                <div class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="tabular-nums">إيصال {{ $deposit->receipt_number }}</span>
                                    <span class="font-normal">{{ $deposit->customer->name }}</span>
                                    <span dir="ltr" class="text-sm font-normal text-ink-muted tabular-nums">{{ $deposit->customer->phone }}</span>
                                </div>
                            </td>
                            <td data-label="الطحين"><span><span dir="ltr" class="tabular-nums">{{ $trim($deposit->flour_kg) }}</span> كغ</span></td>
                            <td data-label="رصيد الخبز">
                                @if ($deposit->bread_kg_entitled !== null && $deposit->status !== \App\Enums\FlourDepositStatus::Cancelled)
                                    <span>
                                        <span class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($deposit->bread_kg_remaining) }}</span> كغ</span>
                                        <span class="text-sm text-ink-muted">من <span dir="ltr" class="tabular-nums">{{ $trim($deposit->bread_kg_entitled) }}</span></span>
                                    </span>
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="آخر سحب">
                                @if ($deposit->withdrawals_max_created_at !== null)
                                    {{ $lastActivity->diffForHumans() }}
                                @elseif ($deposit->isActive())
                                    <span class="text-ink-muted">لم يسحب، دُفع {{ $lastActivity->diffForHumans() }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="الحالة">
                                <span class="inline-flex flex-wrap gap-1">
                                    <x-badge :tone="$deposit->status->tone()">{{ $deposit->status->label() }}</x-badge>
                                    @if ($stale)
                                        <x-badge tone="warning">راكد</x-badge>
                                    @endif
                                </span>
                            </td>
                            <td class="cell-actions">
                                <div class="flex gap-2 md:justify-end">
                                    <x-button-link :href="route('flour.show', $deposit)" variant="secondary" size="sm">التفاصيل</x-button-link>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>

    <x-pagination :paginator="$deposits" />
</div>
