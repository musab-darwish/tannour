@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-3xl flex-col gap-5" wire:poll.30s>
    <p class="text-ink-muted">قارن الأوزان بما تراه في الفرن، وانظر إلى الخبز: لونه ونضجه وحجمه. ثم أكّد الدفعة بتقييم جودتها، أو ارفض أوزانها بسبب إن كانت غير صحيحة، فيعود طحينها وموادها إلى المخزن.</p>

    <section class="flex flex-col gap-3" aria-labelledby="pending-title">
        <h2 id="pending-title" class="text-lg font-bold">
            بانتظار التأكيد
            @if ($pending->isNotEmpty())
                <span class="text-ink-muted tabular-nums">({{ $pending->count() }})</span>
            @endif
        </h2>

        @if ($pending->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا دفعات بانتظار التأكيد.</p>
        @else
            <ul class="flex flex-col gap-3">
                @foreach ($pending as $batch)
                    @php
                        $loss = $batch->unexplainedLoss();
                    @endphp
                    <li wire:key="pending-{{ $batch->id }}" class="flex animate-fade-in flex-col gap-3 rounded-lg border border-line bg-surface p-4">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                            <p class="font-bold tabular-nums">دفعة #{{ $batch->id }}</p>
                            <p class="text-sm text-ink-muted">{{ $batch->recordedBy->name }}، <span class="tabular-nums">{{ $batch->produced_at->translatedFormat('j F، H:i') }}</span></p>
                        </div>

                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4">
                            <div>
                                <dt class="text-sm text-ink-muted">الطحين</dt>
                                <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($batch->flour_kg) }}</span> كغ</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-ink-muted">الخبز الجيد</dt>
                                <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($batch->bread_kg) }}</span> كغ</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-ink-muted">التالف</dt>
                                <dd class="font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($batch->waste_kg) }}</span> كغ</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-ink-muted">هدر غير مفسَّر</dt>
                                <dd @class(['font-bold', 'text-danger-ink' => bccomp($loss, '0', 3) > 0, 'text-success-ink' => bccomp($loss, '0', 3) <= 0])>
                                    <span dir="ltr" class="tabular-nums">{{ $trim($loss) }}</span> كغ
                                </dd>
                            </div>
                        </dl>

                        <p class="text-sm text-ink-muted">
                            @if ($batch->initiative)
                                <span class="block font-medium text-ink">طحين مبادرة {{ $batch->initiative->name }}</span>
                            @endif
                            المتوقع <span dir="ltr" class="tabular-nums">{{ $trim($batch->expectedBread()) }}</span> كغ (× {{ $trim($batch->bread_ratio) }})
                            @if ($batch->materials->isNotEmpty())
                                — {{ $batch->materials->map(fn ($line) => $line->material->name.' '.$trim($line->quantity).' '.$line->material->unit->symbol())->implode('، ') }}
                            @endif
                        </p>

                        @if ($rejectingId === $batch->id)
                            <form wire:submit="reject" class="flex animate-fade-in flex-col gap-3" novalidate>
                                <x-form.input name="rejectReason" label="سبب الرفض" autocomplete="off" placeholder="مثلاً: الخبز الموزون أقل مما سُجّل" autofocus />
                                <div class="flex gap-2 *:flex-1">
                                    <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="reject">رفض الدفعة</x-button>
                                    <x-button variant="secondary" wire:click="closeForms">تراجع</x-button>
                                </div>
                            </form>
                        @elseif ($ratingBadId === $batch->id)
                            <form wire:submit="verifyBad" class="flex animate-fade-in flex-col gap-3" novalidate>
                                <x-form.input name="qualityNote" label="ما السيئ في الخبز؟" autocomplete="off" placeholder="مثلاً: محروق من الأسفل، الفرن حار زيادة" autofocus />
                                <div class="flex gap-2 *:flex-1">
                                    <x-button type="submit" aria-label="تأكيد الدفعة #{{ $batch->id }} بجودة سيئة" wire:loading.attr="disabled" wire:target="verifyBad">تأكيد</x-button>
                                    <x-button variant="secondary" wire:click="closeForms">تراجع</x-button>
                                </div>
                            </form>
                        @elseif ($batch->recorded_by === auth()->id())
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm text-ink-muted">سجّلتها أنت، فيؤكدها مراقب غيرك.</p>
                                <x-button variant="outline-danger" aria-label="رفض الدفعة #{{ $batch->id }}" wire:click="startRejecting({{ $batch->id }})">رفض</x-button>
                            </div>
                        @else
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                                <div class="flex flex-col gap-2" role="group" aria-labelledby="rate-{{ $batch->id }}">
                                    <p id="rate-{{ $batch->id }}" class="text-sm text-ink-muted">أكّد بجودة الخبز:</p>
                                    <div class="grid grid-cols-3 gap-2">
                                        <x-button variant="outline-success" aria-label="تأكيد الدفعة #{{ $batch->id }} بجودة جيدة" wire:click="verify({{ $batch->id }}, 'good')" wire:loading.attr="disabled" wire:target="verify({{ $batch->id }}, 'good')">جيد</x-button>
                                        <x-button variant="secondary" aria-label="تأكيد الدفعة #{{ $batch->id }} بجودة مقبولة" wire:click="verify({{ $batch->id }}, 'acceptable')" wire:loading.attr="disabled" wire:target="verify({{ $batch->id }}, 'acceptable')">مقبول</x-button>
                                        <x-button variant="outline-danger" aria-label="تأكيد الدفعة #{{ $batch->id }} بجودة سيئة" wire:click="startRatingBad({{ $batch->id }})">سيئ</x-button>
                                    </div>
                                </div>
                                <x-button variant="ghost" aria-label="رفض أوزان الدفعة #{{ $batch->id }}" wire:click="startRejecting({{ $batch->id }})">رفض الأوزان</x-button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($decidedToday->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="decided-title">
            <h2 id="decided-title" class="text-lg font-bold">قُرّرت اليوم</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($decidedToday as $batch)
                    <li wire:key="decided-{{ $batch->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                        <p class="flex flex-wrap items-baseline gap-x-2">
                            <span class="font-bold tabular-nums">#{{ $batch->id }}</span>
                            <span><span dir="ltr" class="tabular-nums">{{ $trim($batch->flour_kg) }}</span> كغ طحين ← <span dir="ltr" class="tabular-nums">{{ $trim($batch->bread_kg) }}</span> كغ خبز</span>
                            <span class="text-sm text-ink-muted">{{ $batch->decidedBy?->name }}{{ $batch->decided_by === $batch->recorded_by ? ' (وهو من سجّلها)' : '' }}</span>
                        </p>
                        <span class="flex flex-col items-end gap-1">
                            <span class="flex gap-1">
                                <x-badge :tone="$batch->status->tone()">{{ $batch->status->label() }}</x-badge>
                                @if ($batch->quality)
                                    <x-badge :tone="$batch->quality->tone()">{{ $batch->quality->label() }}</x-badge>
                                @endif
                            </span>
                            @if ($batch->decision_note || $batch->quality_note)
                                <span class="text-sm text-ink-muted">{{ $batch->decision_note ?? $batch->quality_note }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
