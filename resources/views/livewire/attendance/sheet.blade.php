<div class="mx-auto flex max-w-3xl flex-col gap-5">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div class="sm:w-56">
            <x-form.input name="day" label="اليوم" type="date" :max="\App\Support\WorkDay::today()->toDateString()" live compact ltr />
        </div>

        <p class="text-sm text-ink-muted">
            @if ($lastSaved)
                آخر حفظ: {{ $lastSaved->recordedBy->name }}، {{ $lastSaved->updated_at?->timezone(config('app.timezone'))->translatedFormat('j F، H:i') }}
            @else
                {{ $isToday ? 'لم يُسجَّل حضور اليوم بعد.' : 'لم يُسجَّل حضور هذا اليوم.' }}
                @unless ($allLocked)
                    الكل "حاضر" حتى تغيّر.
                @endunless
            @endif
        </p>
    </div>

    @if ($workers->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            لا يوجد عمال يعملون في هذا اليوم.
        </div>
    @else
        <form wire:submit="save" class="flex flex-col gap-5" novalidate>
            @error('entries')
                <p role="alert" class="animate-fade-in rounded-md bg-danger-soft px-3 py-2 text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror

            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($workers as $worker)
                    @php($isHourly = $worker->wageOn($date)?->type === $hourly)
                    <li wire:key="attendance-{{ $worker->id }}-{{ $date->toDateString() }}" class="flex flex-col gap-3 p-4 md:flex-row md:items-center md:justify-between">
                        <div>
                            <p class="font-bold">{{ $worker->name }}</p>
                            <p class="text-sm text-ink-muted">{{ $worker->job }}@if ($isHourly)، بالساعة@endif</p>
                        </div>

                        @if (in_array($worker->id, $locked, true))
                            <div class="flex flex-wrap items-center gap-2 md:justify-end">
                                <span class="text-sm font-medium">{{ $lines->get($worker->id)?->label() ?? 'بلا حضور مسجل' }}</span>
                                <x-badge tone="neutral">في مسير معتمد</x-badge>
                            </div>
                        @else
                            <div class="flex flex-col gap-2 md:items-end">
                                <fieldset class="grid grid-cols-4 gap-1.5">
                                    <legend class="sr-only">حالة {{ $worker->name }}</legend>
                                    @foreach ($statuses as $status)
                                        <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-2 py-2 text-center text-sm font-medium transition-colors has-checked:border-crust has-checked:bg-crust has-checked:text-white has-focus-visible:ring-3 has-focus-visible:ring-crust/30">
                                            <input type="radio" wire:model="entries.{{ $worker->id }}.status" value="{{ $status->value }}" class="sr-only">
                                            {{ $status->label() }}
                                        </label>
                                    @endforeach
                                </fieldset>

                                @if ($isHourly)
                                    <div class="md:w-40">
                                        <x-form.input name="entries.{{ $worker->id }}.hours" label="ساعات العمل" inputmode="decimal" autocomplete="off" hint="للحاضر ونصف اليوم." compact ltr />
                                    </div>
                                @endif

                                @error("entries.{$worker->id}.status")
                                    <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($allLocked)
                <p class="text-sm text-ink-muted">هذا اليوم كله في مسير معتمد. لتصحيحه أُلغِ المسير أولاً.</p>
            @else
                <x-form.actions>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ الحضور</x-button>
                </x-form.actions>
            @endif
        </form>
    @endif
</div>
