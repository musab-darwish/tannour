{{--
    The lines of a purchase being entered (see EditsPurchaseLines): a
    material, a quantity in its unit and the line's total, with flour's
    bags helper and the total so far.
--}}
@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

    <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="lines-title">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="lines-title" class="text-lg font-bold">البنود</h2>
            <p class="text-ink-muted">المجموع <x-money :amount="$runningTotal" class="font-bold text-ink" /></p>
        </div>

        @error('lines')
            <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
        @enderror

        <ol class="flex flex-col gap-3">
            @foreach ($lines as $i => $line)
                @php
                    $material = ctype_digit((string) ($line['material_id'] ?? '')) ? $materials->get((int) $line['material_id']) : null;
                @endphp
                <li wire:key="line-{{ $i }}" class="flex animate-fade-in flex-col gap-3 rounded-md border border-line p-3">
                    <div class="flex items-end gap-2">
                        <div class="min-w-0 flex-1">
                            <x-form.select :name="'lines.'.$i.'.material_id'" :label="'البند '.($i + 1)" wire:model.live="lines.{{ $i }}.material_id">
                                <option value="">اختر المادة...</option>
                                @foreach ($materials as $option)
                                    <option value="{{ $option->id }}">{{ $option->name }} ({{ $option->unit->symbol() }})</option>
                                @endforeach
                            </x-form.select>
                        </div>
                        @if (count($lines) > 1)
                            <x-button variant="ghost" size="sm" wire:click="removeLine({{ $i }})" :aria-label="'حذف البند '.($i + 1)" class="mb-1 text-danger-ink">حذف</x-button>
                        @endif
                    </div>

                    <div @class(['grid gap-3', 'grid-cols-2' => ! $material?->isFlour(), 'grid-cols-2 sm:grid-cols-3' => $material?->isFlour()])>
                        @if ($material?->isFlour())
                            <x-form.input
                                :name="'lines.'.$i.'.bags'"
                                label="أكياس (اختياري)"
                                inputmode="numeric"
                                autocomplete="off"
                                :hint="'× '.$trim($bagWeight).' كغ'"
                                blur
                                compact
                                ltr
                            />
                        @endif
                        <x-form.input :name="'lines.'.$i.'.quantity'" :label="'الكمية'.($material ? ' ('.$material->unit->symbol().')' : '')" inputmode="decimal" autocomplete="off" compact ltr />
                        <x-form.input :name="'lines.'.$i.'.total'" label="إجمالي البند" inputmode="decimal" autocomplete="off" blur compact ltr />
                    </div>
                </li>
            @endforeach
        </ol>

        @if (count($lines) < \App\Services\PurchaseService::MAX_LINES)
            <x-button variant="secondary" wire:click="addLine" class="sm:w-fit">إضافة بند</x-button>
        @endif
    </section>
