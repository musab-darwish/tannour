@php
    use App\Enums\ProductionBatchStatus;
    use App\Enums\QualityRating;
    use App\Support\Arabic;
    use App\Support\Numbers;

    $kg = fn (string $value): string => Numbers::trimDecimal($value).' كغ';
    // Kept left to right inside the Arabic line, so "1.5%" never reads "%1.5" nor "-0.3" "0.3-".
    $percent = fn (?string $value): string => $value === null ? '—' : Numbers::ltr(Numbers::trimDecimal($value).'%');
    $signed = fn (string $value): string => Numbers::ltr((bccomp($value, '0', 3) > 0 ? '+' : '').Numbers::trimDecimal($value)).' كغ';
    $losses = $report['losses'];
    $counted = $report['counted'];
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.production" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        المتوقع = الطحين × نسبة الخبز المحفوظة مع كل دفعة. تدخل الدفعات المؤكدة والمنتظرة؛ المرفوضة والملغاة أعادت مخزونها فلا تُحسب.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.production.print', ['from' => $from, 'to' => $to])" />

    @if ($report['statuses']['pending'] > 0)
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
            {{ Arabic::count($report['statuses']['pending'], 'دفعة واحدة', 'دفعتان', 'دفعات', 'دفعة') }} بانتظار تأكيد المراقب: الأرقام ليست نهائية قبل تأكيدها.
        </p>
    @endif

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الطحين المستهلك</p>
            <p class="text-xl font-bold">{{ $kg($report['totals']['flour']) }}</p>
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الخبز المتوقع</p>
            <p class="text-xl font-bold">{{ $kg($report['totals']['expected']) }}</p>
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الخبز الجيد</p>
            <p class="text-xl font-bold">{{ $kg($report['totals']['bread']) }}</p>
        </div>
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">الهدر كله ({{ $percent($losses['percent']) }})</p>
            <p class="text-xl font-bold">{{ $kg($losses['total']) }}</p>
        </div>
    </div>

    <section class="flex flex-col gap-3" aria-labelledby="losses">
        <h2 id="losses" class="text-lg font-bold">الهدر بأنواعه</h2>
        <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
            <div class="flex items-center justify-between gap-3 px-4 py-3">
                <dt>
                    تالف الفرن
                    <span class="block text-sm text-ink-muted">سجّله مسؤول الإنتاج مع الدفعة.</span>
                </dt>
                <dd class="whitespace-nowrap">{{ $kg($losses['oven']) }}</dd>
            </div>
            <div class="flex items-center justify-between gap-3 px-4 py-3">
                <dt>
                    هدر غير مفسَّر
                    <span class="block text-sm text-ink-muted">المتوقع ناقص الجيد والتالف. إن ثبت يوماً بعد يوم فراجع نسبة الخبز في الإعدادات.</span>
                </dt>
                <dd @class(['whitespace-nowrap', 'text-danger-ink' => bccomp($losses['unexplained'], '0', 3) > 0])>{{ $kg($losses['unexplained']) }}</dd>
            </div>
            <div class="flex items-center justify-between gap-3 px-4 py-3">
                <dt>
                    تالف بعد الخَبز
                    <span class="block text-sm text-ink-muted">بائت أو محروق، سجّله المراقب في مطابقة الخبز.</span>
                </dt>
                <dd class="whitespace-nowrap">{{ $kg($losses['shelf']) }}</dd>
            </div>
            <div class="flex items-center justify-between gap-3 bg-wheat-soft px-4 py-3 font-bold">
                <dt>المجموع، {{ $percent($losses['percent']) }} من المتوقع</dt>
                <dd class="whitespace-nowrap">{{ $kg($losses['total']) }}</dd>
            </div>
        </dl>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="by-product">
        <h2 id="by-product" class="text-lg font-bold">حسب نوع الخبز</h2>
        @if ($report['products'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا دفعات في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الخبز</th>
                        <th scope="col">الدفعات</th>
                        <th scope="col">الطحين</th>
                        <th scope="col">المتوقع</th>
                        <th scope="col">الجيد</th>
                        <th scope="col">تالف الفرن</th>
                        <th scope="col">غير مفسَّر</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['products'] as $line)
                        <tr wire:key="product-{{ $loop->index }}">
                            <td class="cell-title">{{ $line['name'] }}</td>
                            <td data-label="الدفعات">{{ $line['batches'] }}</td>
                            <td data-label="الطحين">{{ $kg($line['flour']) }}</td>
                            <td data-label="المتوقع">{{ $kg($line['expected']) }}</td>
                            <td data-label="الجيد">{{ $kg($line['bread']) }}</td>
                            <td data-label="تالف الفرن">{{ $kg($line['waste']) }}</td>
                            <td data-label="غير مفسَّر">{{ $kg($line['loss']) }} ({{ $percent($line['loss_percent']) }})</td>
                        </tr>
                    @endforeach
                    @if (count($report['products']) > 1)
                        <tr class="font-bold">
                            <td class="cell-title">المجموع</td>
                            <td data-label="الدفعات">{{ $report['totals']['batches'] }}</td>
                            <td data-label="الطحين">{{ $kg($report['totals']['flour']) }}</td>
                            <td data-label="المتوقع">{{ $kg($report['totals']['expected']) }}</td>
                            <td data-label="الجيد">{{ $kg($report['totals']['bread']) }}</td>
                            <td data-label="تالف الفرن">{{ $kg($report['totals']['waste']) }}</td>
                            <td data-label="غير مفسَّر">{{ $kg($report['totals']['loss']) }} ({{ $percent($report['totals']['loss_percent']) }})</td>
                        </tr>
                    @endif
                </tbody>
            </x-table>
        @endif
    </section>

    <div class="grid gap-5 md:grid-cols-2">
        <section class="flex flex-col gap-3" aria-labelledby="sources">
            <h2 id="sources" class="text-lg font-bold">مصدر الطحين</h2>
            <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @forelse ($report['sources'] as $source)
                    <div class="flex items-center justify-between gap-3 px-4 py-3" wire:key="source-{{ $loop->index }}">
                        <dt>{{ $source['name'] }}</dt>
                        <dd class="text-end text-sm">{{ $kg($source['flour']) }} طحين<span class="block text-ink-muted">{{ $kg($source['bread']) }} خبز</span></dd>
                    </div>
                @empty
                    <div class="px-4 py-3 text-ink-muted">لا دفعات.</div>
                @endforelse
            </dl>
        </section>

        <section class="flex flex-col gap-3" aria-labelledby="batches">
            <h2 id="batches" class="text-lg font-bold">الدفعات والجودة</h2>
            <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach (ProductionBatchStatus::cases() as $status)
                    <div class="flex items-center justify-between gap-3 px-4 py-3">
                        <dt><x-badge :tone="$status->tone()">{{ $status->label() }}</x-badge></dt>
                        <dd>{{ $report['statuses'][$status->value] }}</dd>
                    </div>
                @endforeach
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <dt class="text-sm text-ink-muted">جودة المؤكدة</dt>
                    <dd class="flex flex-wrap gap-2">
                        @foreach (QualityRating::cases() as $rating)
                            <x-badge :tone="$rating->tone()">{{ $rating->label() }} {{ $report['quality'][$rating->value] }}</x-badge>
                        @endforeach
                    </dd>
                </div>
            </dl>
        </section>
    </div>

    @if ($report['materials'] !== [])
        <section class="flex flex-col gap-3" aria-labelledby="materials">
            <h2 id="materials" class="text-lg font-bold">المواد الأخرى المستهلكة</h2>
            <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($report['materials'] as $material)
                    <div class="flex items-center justify-between gap-3 px-4 py-3" wire:key="material-{{ $loop->index }}">
                        <dt>{{ $material['name'] }}</dt>
                        <dd>{{ Numbers::trimDecimal($material['quantity']) }} {{ $material['unit']->symbol() }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="counts">
        <h2 id="counts" class="text-lg font-bold">مطابقة الخبز</h2>
        @if ($report['counts']->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لم يُعدّ الخبز في هذه الفترة.</p>
        @else
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-lg border border-line bg-surface px-4 py-3">
                    <p class="text-sm text-ink-muted">نقص عن السجلات</p>
                    <p @class(['text-xl font-bold', 'text-danger-ink' => bccomp($counted['short'], '0', 3) > 0])>{{ $kg($counted['short']) }}</p>
                </div>
                <div class="rounded-lg border border-line bg-surface px-4 py-3">
                    <p class="text-sm text-ink-muted">زيادة عن السجلات</p>
                    <p class="text-xl font-bold">{{ $kg($counted['over']) }}</p>
                </div>
                <div class="rounded-lg border border-line bg-surface px-4 py-3">
                    <p class="text-sm text-ink-muted">تالف بعد الخَبز</p>
                    <p class="text-xl font-bold">{{ $kg($counted['shelf']) }}</p>
                </div>
                <div class="rounded-lg border border-line bg-surface px-4 py-3">
                    <p class="text-sm text-ink-muted">فوق الحد ({{ Numbers::trimDecimal($counted['limit']) }} كغ)</p>
                    <p @class(['text-xl font-bold', 'text-danger-ink' => $counted['over_limit'] > 0])>{{ $counted['over_limit'] }} من {{ $counted['count'] }}</p>
                </div>
            </div>
            <p class="text-sm text-ink-muted">النقص والزيادة مجموعان منفصلان: نقص يوم لا يغطيه زيادة يوم آخر.</p>

            <x-table>
                <thead>
                    <tr>
                        <th scope="col">اليوم</th>
                        <th scope="col">المتوقع</th>
                        <th scope="col">الفعلي</th>
                        <th scope="col">الفرق</th>
                        <th scope="col">تالف</th>
                        <th scope="col">عدّه</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['counts'] as $count)
                        @php($beyond = ! $count->is_opening && \App\Livewire\ProductCounts\Index::overLimit($count->difference_kg, $counted['limit']))
                        <tr wire:key="count-{{ $count->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    {{ $count->work_day->translatedFormat('l j F') }}
                                    <span class="text-sm font-normal text-ink-muted">{{ $count->product->name }}</span>
                                </span>
                            </td>
                            @if ($count->is_opening)
                                <td data-label="المتوقع">—</td>
                                <td data-label="الفعلي">{{ $kg($count->actual_kg) }}</td>
                                <td data-label="الفرق"><x-badge tone="neutral">رصيد افتتاحي</x-badge></td>
                                <td data-label="تالف">—</td>
                            @else
                                <td data-label="المتوقع">{{ $kg($count->expected_kg) }}</td>
                                <td data-label="الفعلي">{{ $kg($count->actual_kg) }}</td>
                                <td data-label="الفرق">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span @class(['font-medium', 'text-danger-ink' => $beyond])>{{ $signed($count->difference_kg) }}</span>
                                        @if ($beyond)
                                            <x-badge tone="danger">فوق الحد</x-badge>
                                        @endif
                                    </span>
                                </td>
                                <td data-label="تالف">
                                    {{ $kg($count->waste_kg) }}
                                    @if ($count->waste_reason)
                                        <span class="block text-sm text-ink-muted">{{ $count->waste_reason }}</span>
                                    @endif
                                </td>
                            @endif
                            <td data-label="عدّه">{{ $count->countedBy->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    @if ($report['daily'] !== [])
        <section class="flex flex-col gap-3" aria-labelledby="daily">
            <h2 id="daily" class="text-lg font-bold">يوماً بيوم</h2>
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">اليوم</th>
                        <th scope="col">المتوقع</th>
                        <th scope="col">الجيد</th>
                        <th scope="col">تالف الفرن</th>
                        <th scope="col">غير مفسَّر</th>
                        <th scope="col">تالف بعد الخَبز</th>
                        <th scope="col">فرق المطابقة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['daily'] as $day)
                        <tr wire:key="day-{{ $day['day']->toDateString() }}" @class(['text-ink-muted' => bccomp($day['expected'], '0', 3) === 0 && $day['difference'] === null])>
                            <td class="cell-title">{{ $day['day']->translatedFormat('l j F') }}</td>
                            <td data-label="المتوقع">{{ $kg($day['expected']) }}</td>
                            <td data-label="الجيد">{{ $kg($day['bread']) }}</td>
                            <td data-label="تالف الفرن">{{ $kg($day['waste']) }}</td>
                            <td data-label="غير مفسَّر">{{ $kg($day['loss']) }} ({{ $percent($day['loss_percent']) }})</td>
                            <td data-label="تالف بعد الخَبز">{{ $kg($day['shelf']) }}</td>
                            <td data-label="فرق المطابقة">
                                @if ($day['difference'] !== null)
                                    {{ $signed($day['difference']) }}
                                @elseif ($day['opened'])
                                    <span class="text-ink-muted">رصيد افتتاحي</span>
                                @else
                                    <span class="text-ink-muted">لم يُعدّ</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif
</div>
