@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
@endphp

<div class="mx-auto flex max-w-4xl flex-col gap-5" @if ($isToday) wire:poll.60s @endif>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold">{{ $day->translatedFormat('l j F Y') }}</h2>
            <p class="text-sm text-ink-muted">
                يوم العمل من <span dir="ltr" class="tabular-nums">{{ $start->format('H:i') }}</span> حتى <span dir="ltr" class="tabular-nums">{{ $start->format('H:i') }}</span> من اليوم التالي.
            </p>
        </div>

        <div class="flex items-center gap-2" role="group" aria-label="التنقل بين الأيام">
            <x-button variant="secondary" size="sm" wire:click="previousDay" aria-label="اليوم السابق">→ السابق</x-button>
            <x-button variant="secondary" size="sm" wire:click="nextDay" aria-label="اليوم التالي" :disabled="$isToday">التالي ←</x-button>
        </div>
    </div>

    <div class="flex flex-col gap-5 transition-opacity duration-150" wire:loading.class="opacity-50" wire:target="previousDay, nextDay">
        @if ($pending > 0)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-warning/40 bg-warning-soft px-4 py-3 text-warning-ink" role="status">
                <p>
                    <span class="font-bold tabular-nums">{{ $pending }}</span>
                    {{ \App\Support\Arabic::count($pending, 'دفعة بانتظار التأكيد', 'دفعتان بانتظار التأكيد', 'دفعات بانتظار التأكيد', 'دفعة بانتظار التأكيد') }}: أرقام هذا اليوم ليست نهائية بعد.
                </p>
                @can(\App\Enums\Permission::VerifyProduction->value)
                    <x-button-link :href="route('production.verify')" variant="secondary" size="sm">تأكيد الإنتاج</x-button-link>
                @endcan
            </div>
        @endif

        @if ($batches->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-8 text-center text-ink-muted">لا دفعات إنتاج في هذا اليوم.</p>
        @else
            @foreach ($products as $product)
                <section class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-label="مجاميع {{ $product['name'] }}">
                    <h3 class="flex flex-wrap items-baseline gap-x-2 text-lg font-bold">
                        {{ $product['name'] }}
                        <span class="text-sm font-normal text-ink-muted tabular-nums">{{ \App\Support\Arabic::count($product['batches'], 'دفعة واحدة', 'دفعتان', 'دفعات', 'دفعة') }}</span>
                    </h3>

                    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-3 lg:grid-cols-6">
                        <div>
                            <dt class="text-sm text-ink-muted">الطحين</dt>
                            <dd class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($product['flour']) }}</span> كغ</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-ink-muted">المتوقع</dt>
                            <dd class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($product['expected']) }}</span> كغ</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-ink-muted">الخبز الجيد</dt>
                            <dd class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($product['bread']) }}</span> كغ</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-ink-muted">التالف</dt>
                            <dd class="font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($product['waste']) }}</span> كغ</dd>
                        </div>
                        <div class="col-span-2">
                            <dt class="text-sm text-ink-muted">هدر غير مفسَّر</dt>
                            <dd @class(['font-bold', 'text-danger-ink' => bccomp($product['loss'], '0', 3) > 0, 'text-success-ink' => bccomp($product['loss'], '0', 3) <= 0])>
                                <span dir="ltr" class="tabular-nums">{{ $trim($product['loss']) }}</span> كغ
                                @if ($product['loss_percent'] !== null)
                                    <span class="font-medium">(<span dir="ltr" class="tabular-nums">{{ $product['loss_percent'] }}%</span> من المتوقع)</span>
                                @endif
                            </dd>
                        </div>
                    </dl>
                </section>
            @endforeach

            @if ($products->isNotEmpty())
                <div class="grid gap-5 md:grid-cols-2">
                    <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="quality-title">
                        <h3 id="quality-title" class="font-bold">جودة الدفعات المؤكدة</h3>
                        <ul class="flex flex-wrap gap-2">
                            @foreach ($quality as $line)
                                <li><x-badge :tone="$line['rating']->tone()" class="gap-1.5">{{ $line['rating']->label() }} <span class="font-bold tabular-nums">{{ $line['count'] }}</span></x-badge></li>
                            @endforeach
                        </ul>
                    </section>

                    <section class="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="materials-title">
                        <h3 id="materials-title" class="font-bold">المواد الأخرى المستهلكة</h3>
                        @if ($materials->isEmpty())
                            <p class="text-sm text-ink-muted">لم تُستهلك مواد أخرى.</p>
                        @else
                            <ul class="flex flex-col gap-1">
                                @foreach ($materials as $line)
                                    <li class="flex justify-between gap-3">
                                        <span>{{ $line['material']->name }}</span>
                                        <span><span dir="ltr" class="tabular-nums">{{ $trim($line['quantity']) }}</span> {{ $line['material']->unit->symbol() }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                </div>
            @endif

            <section class="flex flex-col gap-3" aria-labelledby="batches-title">
                <div>
                    <h3 id="batches-title" class="text-lg font-bold">الدفعات</h3>
                    <p class="text-sm text-ink-muted">المرفوضة والملغاة لا تدخل المجاميع: عاد طحينها وموادها إلى المخزن.</p>
                </div>

                <x-table>
                    <thead>
                        <tr>
                            <th scope="col">الدفعة</th>
                            <th scope="col">الوقت</th>
                            <th scope="col">سجّلها</th>
                            <th scope="col">الطحين</th>
                            <th scope="col">الجيد</th>
                            <th scope="col">التالف</th>
                            <th scope="col">الهدر</th>
                            <th scope="col">الحالة</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($batches as $batch)
                            @php
                                $loss = $batch->unexplainedLoss();
                            @endphp
                            <tr wire:key="day-batch-{{ $batch->id }}" @class(['opacity-60' => ! $batch->status->counts()])>
                                <td class="cell-title tabular-nums">#{{ $batch->id }}@if ($products->count() > 1) <span class="font-normal text-ink-muted">{{ $batch->product->name }}</span>@endif @if ($batch->initiative) <span class="block text-sm font-normal text-ink-muted">{{ $batch->initiative->name }}</span>@endif</td>
                                <td data-label="الوقت"><span dir="ltr" class="tabular-nums">{{ $batch->produced_at->format('H:i') }}</span></td>
                                <td data-label="سجّلها">{{ $batch->recordedBy->name }}</td>
                                <td data-label="الطحين"><span class="whitespace-nowrap"><span dir="ltr" class="tabular-nums">{{ $trim($batch->flour_kg) }}</span> كغ</span></td>
                                <td data-label="الخبز الجيد"><span class="whitespace-nowrap"><span dir="ltr" class="tabular-nums">{{ $trim($batch->bread_kg) }}</span> كغ</span></td>
                                <td data-label="التالف"><span class="whitespace-nowrap"><span dir="ltr" class="tabular-nums">{{ $trim($batch->waste_kg) }}</span> كغ</span></td>
                                <td data-label="هدر غير مفسَّر" @class(['text-danger-ink' => $batch->status->counts() && bccomp($loss, '0', 3) > 0])><span class="whitespace-nowrap"><span dir="ltr" class="tabular-nums">{{ $trim($loss) }}</span> كغ</span></td>
                                <td data-label="الحالة">
                                    <span class="inline-flex flex-wrap gap-1">
                                        <x-badge :tone="$batch->status->tone()">{{ $batch->status->label() }}</x-badge>
                                        @if ($batch->quality)
                                            <x-badge :tone="$batch->quality->tone()">{{ $batch->quality->label() }}</x-badge>
                                        @endif
                                    </span>
                                    @if ($batch->decision_note || $batch->quality_note)
                                        <span class="mt-1 block text-sm text-ink-muted">{{ $batch->decision_note ?? $batch->quality_note }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </section>
        @endif
    </div>
</div>
