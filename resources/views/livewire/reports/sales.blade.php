@php
    use App\Support\Arabic;
    use App\Support\Numbers;

    $kg = fn (string $value): string => Numbers::trimDecimal($value).' كغ';
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.sales" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        المبيعات بتاريخ إصدار الفاتورة، والمقبوض بتاريخ وصول المال: فاتورة المؤسسة الآجلة مبيعات يومها، ومالها يُحسب يوم يصل.
        الفاتورة الملغاة لا تُحسب في المبيعات أبداً.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.sales.print', ['from' => $from, 'to' => $to])" />

    @if ($period->isOpen())
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">اليوم ضمن الفترة: الأرقام تكبر مع كل بيع حتى ينتهي.</p>
    @endif

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">المبيعات ({{ $report['sold']['count'] === 0 ? 'لا فواتير' : Arabic::count($report['sold']['count'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }})</p>
            <x-money :amount="$report['sold']['total']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الخبز المباع</p>
            <p class="text-xl font-bold">{{ $kg($report['sold']['kg']) }}</p>
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">صافي المقبوض</p>
            <x-money :amount="$report['received']['net']" class="text-xl font-bold" />
        </div>
    </div>

    <section class="flex flex-col gap-3" aria-labelledby="by-kind">
        <h2 id="by-kind" class="text-lg font-bold">حسب نوع البيع</h2>
        <x-table>
            <thead>
                <tr>
                    <th scope="col">النوع</th>
                    <th scope="col">الفواتير</th>
                    <th scope="col">الخبز</th>
                    <th scope="col">المبلغ</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['kinds'] as $kind)
                    <tr wire:key="kind-{{ $kind['key'] }}" @class(['text-ink-muted' => $kind['count'] === 0])>
                        <td class="cell-title">{{ $kind['label'] }}</td>
                        <td data-label="الفواتير">{{ $kind['count'] }}</td>
                        <td data-label="الخبز">{{ $kg($kind['kg']) }}</td>
                        <td data-label="المبلغ"><x-money :amount="$kind['total']" /></td>
                    </tr>
                @endforeach
                <tr class="font-bold">
                    <td class="cell-title">المجموع</td>
                    <td data-label="الفواتير">{{ $report['sold']['count'] }}</td>
                    <td data-label="الخبز">{{ $kg($report['sold']['kg']) }}</td>
                    <td data-label="المبلغ"><x-money :amount="$report['sold']['total']" /></td>
                </tr>
            </tbody>
        </x-table>
        <p class="text-sm text-ink-muted">خبز خدمة الطحين هو ما يحق لأصحاب الطحين، لا ما سحبوه.</p>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="received">
        <h2 id="received" class="text-lg font-bold">المقبوض حسب طريقة الدفع</h2>
        <dl class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
            <div class="flex items-center justify-between gap-3 px-4 py-3">
                <dt>نقداً</dt>
                <dd><x-money :amount="$report['received']['cash']" /></dd>
            </div>
            @forelse ($report['received']['transfers'] as $transfer)
                <div class="flex items-center justify-between gap-3 px-4 py-3" wire:key="transfer-{{ $loop->index }}">
                    <dt>تحويل مؤكد: {{ $transfer['name'] }}</dt>
                    <dd><x-money :amount="$transfer['amount']" /></dd>
                </div>
            @empty
                <div class="flex items-center justify-between gap-3 px-4 py-3">
                    <dt>تحويلات مؤكدة</dt>
                    <dd><x-money amount="0" /></dd>
                </div>
            @endforelse
            @foreach (['refunds_cash' => 'مردود نقداً', 'refunds_transfer' => 'مردود بتحويل'] as $key => $label)
                @if (bccomp($report['received'][$key], '0', 2) > 0)
                    <div class="flex items-center justify-between gap-3 px-4 py-3 text-danger-ink" wire:key="{{ $key }}">
                        <dt>{{ $label }}</dt>
                        <dd><x-money :amount="bcmul($report['received'][$key], '-1', 2)" /></dd>
                    </div>
                @endif
            @endforeach
            <div class="flex items-center justify-between gap-3 bg-wheat-soft px-4 py-3 font-bold">
                <dt>صافي المقبوض</dt>
                <dd><x-money :amount="$report['received']['net']" /></dd>
            </div>
        </dl>
        @if ($report['received']['pending_count'] > 0)
            <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
                و{{ Arabic::count($report['received']['pending_count'], 'تحويل واحد', 'تحويلان', 'تحويلات', 'تحويلاً') }} بانتظار التأكيد بمبلغ {{ \App\Support\Money::display($report['received']['pending']) }}، لا تُحسب حتى تُؤكَّد.
            </p>
        @endif
        <p class="text-sm text-ink-muted">يشمل ما دفعته المؤسسات عن فواتير قديمة، فلا يساوي المبيعات بالضرورة.</p>
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="discounts">
        <h2 id="discounts" class="text-lg font-bold">الخصومات</h2>
        @if ($report['discounts']['count'] === 0)
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا خصومات في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">أعطاها</th>
                        <th scope="col">الفواتير</th>
                        <th scope="col">مجموع الخصم</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['discounts']['by'] as $row)
                        <tr wire:key="discount-{{ $loop->index }}">
                            <td class="cell-title">{{ $row['name'] }}</td>
                            <td data-label="الفواتير">{{ $row['count'] }}</td>
                            <td data-label="مجموع الخصم"><x-money :amount="$row['total']" /></td>
                        </tr>
                    @endforeach
                    <tr class="font-bold">
                        <td class="cell-title">المجموع</td>
                        <td data-label="الفواتير">{{ $report['discounts']['count'] }}</td>
                        <td data-label="مجموع الخصم"><x-money :amount="$report['discounts']['total']" /></td>
                    </tr>
                </tbody>
            </x-table>
        @endif
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="cancelled">
        <h2 id="cancelled" class="text-lg font-bold">الفواتير الملغاة</h2>
        @if ($report['cancelled']->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لم تُلغَ فاتورة في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الفاتورة</th>
                        <th scope="col">ألغيت</th>
                        <th scope="col">ألغاها</th>
                        <th scope="col">السبب</th>
                        <th scope="col">المبلغ</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['cancelled'] as $invoice)
                        <tr wire:key="cancelled-{{ $invoice->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    <a href="{{ route('invoices.show', $invoice) }}" wire:navigate class="text-crust hover:underline"><span dir="ltr">{{ $invoice->number }}</span></a>
                                    <span class="text-sm font-normal text-ink-muted">{{ $invoice->initiative_id ? 'بيع مدعوم' : $invoice->type->label() }}، صدرت {{ $invoice->issued_at->translatedFormat('j F') }}</span>
                                </span>
                            </td>
                            <td data-label="ألغيت"><span dir="ltr">{{ $invoice->cancelled_at->format('Y-m-d H:i') }}</span></td>
                            <td data-label="ألغاها">{{ $invoice->cancelledBy?->name }}</td>
                            <td data-label="السبب">{{ $invoice->cancelled_reason }}</td>
                            <td data-label="المبلغ"><x-money :amount="$invoice->total" /></td>
                        </tr>
                    @endforeach
                    <tr class="font-bold">
                        <td class="cell-title">المجموع ({{ $report['cancelled']->count() }})</td>
                        <td data-label="المبلغ" colspan="4"><x-money :amount="$report['cancelled_total']" /></td>
                    </tr>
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
                        <th scope="col">الفواتير</th>
                        <th scope="col">الخبز</th>
                        <th scope="col">المحل</th>
                        <th scope="col">المؤسسات</th>
                        <th scope="col">المجموع</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['daily'] as $day)
                        <tr wire:key="day-{{ $day['day']->toDateString() }}" @class(['text-ink-muted' => $day['count'] === 0])>
                            <td class="cell-title">{{ $day['day']->translatedFormat('l j F') }}</td>
                            <td data-label="الفواتير">{{ $day['count'] }}</td>
                            <td data-label="الخبز">{{ $kg($day['kg']) }}</td>
                            <td data-label="المحل"><x-money :amount="$day['shop']" /></td>
                            <td data-label="المؤسسات"><x-money :amount="$day['institutions']" /></td>
                            <td data-label="المجموع" class="font-bold"><x-money :amount="$day['total']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif
</div>
