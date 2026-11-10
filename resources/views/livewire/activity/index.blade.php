<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <p class="text-ink-muted">كل ما جرى في النظام: من فعله، ومتى، وما تغيّر. السجل للقراءة فقط ولا يُحذف منه شيء.</p>

    {{-- Filters: each change reloads the list (and the address bar keeps it). --}}
    <section class="rounded-lg border border-line bg-surface p-4" aria-label="تصفية السجل">
        {{-- Two per row on phones, so the log itself starts high on the screen. --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-form.select name="area" label="القسم" wire:model.live="area">
                <option value="">كل الأقسام</option>
                @foreach ($areas as $option)
                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                @endforeach
            </x-form.select>

            <x-form.select name="user" label="الشخص" wire:model.live="user">
                <option value="">الجميع</option>
                @foreach ($people as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </x-form.select>

            <x-form.input name="from" label="من تاريخ" type="date" :max="now()->toDateString()" live compact />
            <x-form.input name="to" label="إلى تاريخ" type="date" :max="now()->toDateString()" live compact />
        </div>

        @if ($this->hasFilters())
            <div class="mt-3 flex justify-end">
                <x-button variant="ghost" size="sm" wire:click="clearFilters">إزالة التصفية</x-button>
            </div>
        @endif
    </section>

    <div class="flex flex-col gap-6 transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="area, user, from, to, clearFilters, nextPage, previousPage">
        @forelse ($days as $date => $entries)
            <section wire:key="day-{{ $date }}" class="flex flex-col gap-3">
                <h2 class="sticky top-0 z-[1] -mx-1 bg-dough/95 px-1 py-1 text-lg font-bold backdrop-blur-sm">
                    {{ $this->dayLabel($date) }}
                </h2>

                <ol class="flex flex-col gap-2">
                    @foreach ($entries as $entry)
                        <li wire:key="entry-{{ $entry->id() }}" class="flex gap-3 rounded-lg border border-line bg-surface p-4">
                            {{-- A colored dot carries the tone; the sentence carries the meaning. --}}
                            <span
                                @class([
                                    'mt-2 size-2.5 shrink-0 rounded-full',
                                    'bg-success' => $entry->tone() === 'success',
                                    'bg-warning' => $entry->tone() === 'warning',
                                    'bg-danger' => $entry->tone() === 'danger',
                                    'bg-line' => $entry->tone() === 'neutral',
                                ])
                                aria-hidden="true"
                            ></span>

                            <div class="flex min-w-0 flex-1 flex-col gap-2">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                    <p class="leading-relaxed">
                                        @if ($entry->actorName())
                                            <span class="font-bold">{{ $entry->actorName() }}</span>
                                        @endif
                                        {{ $entry->label() }}@if ($entry->subjectName()):
                                            <span class="font-bold">{{ $entry->subjectName() }}</span>
                                        @endif
                                    </p>

                                    <time
                                        datetime="{{ $entry->time()->toIso8601String() }}"
                                        title="{{ $entry->time()->translatedFormat('l j F Y، H:i:s') }}"
                                        class="shrink-0 text-sm text-ink-muted tabular-nums"
                                    >
                                        {{ $entry->time()->format('H:i') }}
                                        <span class="max-sm:hidden">· {{ $entry->time()->diffForHumans() }}</span>
                                    </time>
                                </div>

                                @if ($changes = $entry->changes())
                                    <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 rounded-md bg-dough/70 px-3 py-2.5 text-sm">
                                        @foreach ($changes as $change)
                                            <dt class="text-ink-muted">{{ $change['label'] }}</dt>
                                            <dd class="flex flex-wrap items-center gap-1.5 break-words">
                                                @switch($change['kind'])
                                                    @case('change')
                                                        <span class="text-ink-muted line-through decoration-ink-muted/50">{{ $change['old'] }}</span>
                                                        <span class="text-ink-muted" aria-label="صار">←</span>
                                                        <span class="font-medium">{{ $change['new'] }}</span>
                                                        @break

                                                    @case('list')
                                                        @foreach ($change['added'] as $item)
                                                            <x-badge tone="success">+ {{ $item }}</x-badge>
                                                        @endforeach
                                                        @foreach ($change['removed'] as $item)
                                                            <x-badge tone="danger" class="line-through">− {{ $item }}</x-badge>
                                                        @endforeach
                                                        @break

                                                    @default
                                                        <span class="font-medium">{{ $change['new'] }}</span>
                                                @endswitch
                                            </dd>
                                        @endforeach
                                    </dl>
                                @endif

                                @if ($entry->ip())
                                    <p class="text-xs text-ink-muted" title="{{ $entry->userAgent() }}">
                                        من الجهاز <span dir="ltr" class="tabular-nums">{{ $entry->ip() }}</span>
                                    </p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        @empty
            <div class="flex flex-col items-center gap-2 rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
                <p class="text-lg font-bold">لا توجد نشاطات</p>
                <p class="text-ink-muted">
                    {{ $this->hasFilters() ? 'لا شيء يطابق التصفية الحالية.' : 'سيظهر هنا كل ما يجري في النظام.' }}
                </p>
            </div>
        @endforelse
    </div>

    <x-pagination :paginator="$page" />
</div>
