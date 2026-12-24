@php
    use App\Enums\ProductionBatchStatus;
    use App\Enums\QualityRating;
    use App\Support\Arabic;
    use App\Support\Numbers;

    $kg = fn (string $value): string => Numbers::trimDecimal($value).' كغ';
    $percent = fn (?string $value): string => $value === null ? '—' : Numbers::ltr(Numbers::trimDecimal($value).'%');
    $signed = fn (string $value): string => (bccomp($value, '0', 3) > 0 ? '+' : '').Numbers::trimDecimal($value);
    $losses = $report['losses'];
    $counted = $report['counted'];
@endphp

<x-print-sheet :title="'تقرير الإنتاج والهدر، '.$period->label()" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>تقرير الإنتاج والهدر</h1>
        <p>{{ $period->label() }}@unless ($period->isSingleDay()) (عدد الأيام: {{ $period->days() }})@endunless</p>
        @if ($report['statuses']['pending'] > 0)
            <p class="muted">فيه {{ Arabic::count($report['statuses']['pending'], 'دفعة واحدة', 'دفعتان', 'دفعات', 'دفعة') }} بانتظار التأكيد: الأرقام ليست نهائية.</p>
        @endif
    </x-slot>

    <dl class="figures">
        <div><dt>الطحين المستهلك</dt><dd>{{ $kg($report['totals']['flour']) }}</dd></div>
        <div><dt>الخبز المتوقع</dt><dd>{{ $kg($report['totals']['expected']) }}</dd></div>
        <div><dt>الخبز الجيد</dt><dd>{{ $kg($report['totals']['bread']) }}</dd></div>
        <div><dt>الهدر كله</dt><dd>{{ $kg($losses['total']) }} ({{ $percent($losses['percent']) }})</dd></div>
    </dl>

    <section>
        <h2>الهدر بأنواعه</h2>
        <table>
            <tbody>
                <tr><td>تالف الفرن (مع الدفعة)</td><td>{{ $kg($losses['oven']) }}</td></tr>
                <tr><td>هدر غير مفسَّر (المتوقع ناقص الجيد والتالف)</td><td>{{ $kg($losses['unexplained']) }}</td></tr>
                <tr><td>تالف بعد الخَبز (في المطابقة)</td><td>{{ $kg($losses['shelf']) }}</td></tr>
                <tr class="closing"><td>المجموع، {{ $percent($losses['percent']) }} من المتوقع</td><td>{{ $kg($losses['total']) }}</td></tr>
            </tbody>
        </table>
    </section>

    @if ($report['products'] !== [])
        <section>
            <h2>حسب نوع الخبز</h2>
            <table>
                <thead>
                    <tr><th>الخبز</th><th>الدفعات</th><th>الطحين</th><th>المتوقع</th><th>الجيد</th><th>تالف الفرن</th><th>غير مفسَّر</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['products'] as $line)
                        <tr>
                            <td>{{ $line['name'] }}</td>
                            <td>{{ $line['batches'] }}</td>
                            <td>{{ $kg($line['flour']) }}</td>
                            <td>{{ $kg($line['expected']) }}</td>
                            <td>{{ $kg($line['bread']) }}</td>
                            <td>{{ $kg($line['waste']) }}</td>
                            <td>{{ $kg($line['loss']) }} ({{ $percent($line['loss_percent']) }})</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <section>
            <h2>مصدر الطحين والدفعات</h2>
            <table>
                <tbody>
                    @foreach ($report['sources'] as $source)
                        <tr><td>{{ $source['name'] }}</td><td>{{ $kg($source['flour']) }} طحين، {{ $kg($source['bread']) }} خبز</td></tr>
                    @endforeach
                    <tr>
                        <td>الدفعات</td>
                        <td>{{ collect(ProductionBatchStatus::cases())->map(fn ($status) => $status->label().' '.$report['statuses'][$status->value])->implode('، ') }}</td>
                    </tr>
                    <tr>
                        <td>جودة المؤكدة</td>
                        <td>{{ collect(QualityRating::cases())->map(fn ($rating) => $rating->label().' '.$report['quality'][$rating->value])->implode('، ') }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    @endif

    @if ($report['materials'] !== [])
        <section>
            <h2>المواد الأخرى المستهلكة</h2>
            <p>{{ collect($report['materials'])->map(fn ($material) => $material['name'].' '.Numbers::trimDecimal($material['quantity']).' '.$material['unit']->symbol())->implode('، ') }}</p>
        </section>
    @endif

    @if ($report['counts']->isNotEmpty())
        <section>
            <h2>مطابقة الخبز</h2>
            <p>نقص عن السجلات {{ $kg($counted['short']) }}، وزيادة {{ $kg($counted['over']) }}، وتالف بعد الخَبز {{ $kg($counted['shelf']) }}. فوق الحد ({{ Numbers::trimDecimal($counted['limit']) }} كغ): {{ $counted['over_limit'] }} من {{ $counted['count'] }}.</p>
            <table>
                <thead>
                    <tr><th>اليوم</th><th>الخبز</th><th>المتوقع</th><th>الفعلي</th><th>الفرق</th><th>تالف</th><th>عدّه</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['counts'] as $count)
                        <tr>
                            <td>{{ $count->work_day->translatedFormat('j F') }}</td>
                            <td>{{ $count->product->name }}</td>
                            @if ($count->is_opening)
                                <td>—</td><td>{{ $kg($count->actual_kg) }}</td><td>رصيد افتتاحي</td><td>—</td>
                            @else
                                <td>{{ $kg($count->expected_kg) }}</td>
                                <td>{{ $kg($count->actual_kg) }}</td>
                                <td><span class="ltr">{{ $signed($count->difference_kg) }}</span>@if (\App\Livewire\ProductCounts\Index::overLimit($count->difference_kg, $counted['limit'])) (فوق الحد)@endif</td>
                                <td>{{ $kg($count->waste_kg) }}@if ($count->waste_reason): {{ $count->waste_reason }}@endif</td>
                            @endif
                            <td>{{ $count->countedBy->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($report['daily'] !== [])
        <section>
            <h2>يوماً بيوم</h2>
            <table>
                <thead>
                    <tr><th>اليوم</th><th>المتوقع</th><th>الجيد</th><th>تالف الفرن</th><th>غير مفسَّر</th><th>بعد الخَبز</th><th>فرق المطابقة</th></tr>
                </thead>
                <tbody>
                    @foreach ($report['daily'] as $day)
                        <tr>
                            <td>{{ $day['day']->translatedFormat('l j F') }}</td>
                            <td>{{ $kg($day['expected']) }}</td>
                            <td>{{ $kg($day['bread']) }}</td>
                            <td>{{ $kg($day['waste']) }}</td>
                            <td>{{ $kg($day['loss']) }} ({{ $percent($day['loss_percent']) }})</td>
                            <td>{{ $kg($day['shelf']) }}</td>
                            <td>@if ($day['difference'] !== null)<span class="ltr">{{ $signed($day['difference']) }}</span>@elseif ($day['opened'])رصيد افتتاحي@else لم يُعدّ@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <footer class="muted">
        المتوقع = الطحين × نسبة الخبز المحفوظة مع كل دفعة. تدخل الدفعات المؤكدة والمنتظرة. يوم العمل يبدأ الساعة <span class="ltr">{{ \App\Support\WorkDay::startHour() }}:00</span>.
    </footer>
</x-print-sheet>
