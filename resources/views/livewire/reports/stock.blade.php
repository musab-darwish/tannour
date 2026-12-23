@php
    use App\Services\StockReportService;
    use App\Support\Numbers;

    $flour = $report['flour'];
    $qty = fn (string $quantity, $material): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' '.$material->unit->symbol();
    $signed = fn (string $quantity, $material): string => Numbers::ltr((bccomp($quantity, '0', 3) > 0 ? '+' : '').Numbers::trimDecimal($quantity)).' '.$material->unit->symbol();
    $kg = fn (string $quantity): string => Numbers::ltr(Numbers::trimDecimal($quantity)).' كغ';
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.stock" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        الحركة بيوم العمل الذي سُجّلت فيه، وتسوية الجرد يوم اعتماده. الإلغاء يُطرح مما ألغاه. رصيد أول الفترة من كل ما قبلها، فيطابق آخرها شاشة المخزون.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.stock.print', ['from' => $from, 'to' => $to])" />

    @if ($report['negative'] !== [])
        <p class="rounded-md bg-danger-soft px-3 py-2 text-sm font-medium text-danger-ink">
            رصيد سالب الآن:
            @foreach ($report['negative'] as $line)
                {{ $line['material']->name }} ({{ $qty($line['balance'], $line['material']) }}){{ $loop->last ? '.' : '، ' }}
            @endforeach
            سجّل الإنتاج استهلاكاً قبل تسجيل المشتريات: تُسجَّل المشتريات أو يُجرد.
        </p>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="flour">
        <h2 id="flour" class="text-lg font-bold">الطحين</h2>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <div class="rounded-lg border border-line bg-surface p-4">
                <h3 class="mb-2 font-bold">دخل في الفترة</h3>
                <dl class="flex flex-col gap-1">
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">اشتراه المخبز</dt><dd class="shrink-0">{{ $kg($flour['came']['purchased']) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">طحين الزبائن</dt><dd class="shrink-0">{{ $kg($flour['came']['deposited']) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">تبرعات المبادرات</dt><dd class="shrink-0">{{ $kg($flour['came']['donated']) }}</dd></div>
                </dl>
            </div>
            <div class="rounded-lg border border-line bg-surface p-4">
                <h3 class="mb-2 font-bold">خُبز في الفترة</h3>
                <dl class="flex flex-col gap-1">
                    @forelse ($flour['baked'] as $source)
                        <div class="flex justify-between gap-2"><dt class="text-ink-muted">{{ $source['label'] }}</dt><dd class="shrink-0">{{ $kg($source['kg']) }}</dd></div>
                    @empty
                        <p class="text-ink-muted">لا إنتاج في الفترة.</p>
                    @endforelse
                    @if (count($flour['baked']) > 1)
                        <div class="flex justify-between gap-2 border-t border-line pt-1 font-bold"><dt>المجموع</dt><dd class="shrink-0">{{ $kg($flour['baked_total']) }}</dd></div>
                    @endif
                </dl>
            </div>
            <div class="rounded-lg border border-crust/40 bg-wheat-soft p-4">
                <h3 class="mb-2 font-bold">في المخزن الآن</h3>
                <dl class="flex flex-col gap-1">
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">إجمالي الطحين</dt><dd class="shrink-0">{{ $kg($flour['held']['in_store']) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">ناقص: أرصدة الزبائن</dt><dd class="shrink-0">{{ $kg($flour['held']['owed']) }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-ink-muted">ناقص: المبادرات</dt><dd class="shrink-0">{{ $kg($flour['held']['initiatives']) }}</dd></div>
                    <div @class(['flex justify-between gap-2 border-t border-line pt-1 font-bold', 'text-danger-ink' => bccomp($flour['held']['bakery'], '0', 3) < 0])><dt>طحين المخبز</dt><dd class="shrink-0">{{ Numbers::ltr(Numbers::trimDecimal($flour['held']['bakery'])) }} كغ</dd></div>
                </dl>
            </div>
        </div>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="materials">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="materials" class="text-lg font-bold">حركة المواد</h2>
            @if ($report['value'] !== null)
                <p class="text-ink-muted">قيمة المخزون الآن: <x-money :amount="$report['value']" class="font-bold text-ink" /> <span class="text-sm">(الطحين: طحين المخبز وحده)</span></p>
            @endif
        </div>

        @if ($report['materials'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا حركة في المخزن في هذه الفترة.</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ($report['materials'] as $row)
                    @php($material = $row['material'])
                    <article class="rounded-lg border border-line bg-surface p-4" wire:key="material-{{ $material->id }}">
                        <h3 class="mb-2 font-bold">
                            <a href="{{ route('materials.show', $material) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $material->name }}</a>
                        </h3>
                        <dl class="flex flex-col gap-1">
                            <div class="flex justify-between gap-2"><dt class="text-ink-muted">أول الفترة</dt><dd class="shrink-0">{{ $qty($row['opening'], $material) }}</dd></div>
                            @foreach (StockReportService::KINDS as $key => $kind)
                                @continue(bccomp($row['kinds'][$key], '0', 3) === 0)
                                <div class="flex justify-between gap-2">
                                    <dt class="text-ink-muted">{{ in_array($key, ['baked', 'damaged'], true) ? 'خرج: ' : ($key === 'counted' ? '' : 'دخل: ') }}{{ $kind['label'] }}</dt>
                                    <dd @class(['font-medium', 'text-danger-ink' => $key === 'counted' && bccomp($row['kinds'][$key], '0', 3) < 0])>
                                        {{ $key === 'counted' ? $signed($row['kinds'][$key], $material) : $qty($row['kinds'][$key], $material) }}
                                        @if ($key === 'counted' && $row['counted_value'] !== null)
                                            <span class="text-sm text-ink-muted">(<x-money :amount="ltrim($row['counted_value'], '-')" />)</span>
                                        @elseif ($key === 'damaged' && $row['damaged_value'] !== null)
                                            <span class="text-sm text-ink-muted">(<x-money :amount="$row['damaged_value']" />)</span>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                            <div @class(['flex justify-between gap-2 border-t border-line pt-1 font-bold', 'text-danger-ink' => bccomp($row['closing'], '0', 3) < 0])>
                                <dt>آخر الفترة</dt>
                                <dd>{{ Numbers::ltr(Numbers::trimDecimal($row['closing'])) }} {{ $material->unit->symbol() }}</dd>
                            </div>
                        </dl>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="counts">
        <h2 id="counts" class="text-lg font-bold">الجرد</h2>
        @if ($report['counts'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لم يُعتمد أو يُرفض جرد في هذه الفترة.</p>
        @else
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($report['counts'] as $line)
                    @php($count = $line['count'])
                    <li class="flex flex-col gap-2 px-4 py-3" wire:key="count-{{ $count->id }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <a href="{{ route('stock-counts.show', $count) }}" wire:navigate class="font-bold text-crust underline-offset-4 hover:underline">
                                جرد {{ $count->decided_at->translatedFormat('l j F') }}
                            </a>
                            <x-badge :tone="$count->status->tone()">{{ $count->status->label() }}{{ $count->decidedBy ? '، '.$count->decidedBy->name : '' }}</x-badge>
                        </div>
                        @if ($line['differences'] === [])
                            <p class="text-sm text-ink-muted">طابق المسجَّل في كل مواده.</p>
                        @else
                            <ul class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                @foreach ($line['differences'] as $difference)
                                    <li>
                                        {{ $difference['material']->name }}:
                                        <span @class(['font-bold', 'text-danger-ink' => bccomp($difference['difference'], '0', 3) < 0])>{{ $signed($difference['difference'], $difference['material']) }}</span>
                                        @if ($difference['value'] !== null)
                                            <span class="text-ink-muted">(<x-money :amount="ltrim($difference['value'], '-')" />)</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
