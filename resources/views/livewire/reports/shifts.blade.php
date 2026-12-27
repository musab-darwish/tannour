@php
    use App\Support\Arabic;
    use App\Support\Money;

    $totals = $report['totals'];
    $closed = collect($report['shifts'])->filter(fn ($line) => $line['shift']->closed_at !== null);
    $open = collect($report['shifts'])->filter(fn ($line) => $line['shift']->closed_at === null);
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.shifts" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        الوردية تُحسب ليوم العمل الذي فُتحت فيه، بأرقامها كما حُفظت عند عدّها. العجز والزيادة مجموعان منفصلان: زيادة يوم لا تمحو عجز يوم آخر.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.shifts.print', ['from' => $from, 'to' => $to])" />

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الورديات المغلقة</p>
            <p class="text-xl font-bold">{{ $totals['closed'] }}@if ($totals['open'] > 0) <span class="text-sm font-medium text-warning-ink">ومعها {{ Arabic::count($totals['open'], 'وردية مفتوحة', 'ورديتان مفتوحتان', 'ورديات مفتوحة', 'وردية مفتوحة') }}</span>@endif</p>
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">العجز</p>
            <x-money :amount="$totals['short']" :class="'text-xl font-bold'.(bccomp($totals['short'], '0', 2) > 0 ? ' text-danger-ink' : '')" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">الزيادة</p>
            <x-money :amount="$totals['over']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">النقد المُسلَّم</p>
            <x-money :amount="$totals['handed_over']" class="text-xl font-bold" />
        </div>
    </div>

    @if ($totals['handover_off'] > 0)
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
            {{ Arabic::count($totals['handover_off'], 'وردية واحدة فُتحت', 'ورديتان فُتحتا', 'ورديات فُتحت', 'وردية فُتحت') }} بمبلغ يختلف عما تركته الوردية قبلها في الدرج (مبيّن تحت كل وردية).
        </p>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="cashiers">
        <h2 id="cashiers" class="text-lg font-bold">حسب الكاشير</h2>
        @if ($report['cashiers'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا ورديات في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الكاشير</th>
                        <th scope="col">الورديات</th>
                        <th scope="col">الفواتير</th>
                        <th scope="col">نقد مستلم</th>
                        <th scope="col">تحويلات</th>
                        <th scope="col">العجز</th>
                        <th scope="col">الزيادة</th>
                        <th scope="col">الخصومات</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['cashiers'] as $cashier)
                        <tr wire:key="cashier-{{ $cashier['user']->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    {{ $cashier['user']->name }}
                                    @if ($cashier['off'] > 0)
                                        <span class="text-sm font-normal text-ink-muted">فرق في {{ Arabic::count($cashier['off'], 'وردية واحدة', 'ورديتين', 'ورديات', 'وردية') }}{{ $cashier['worst'] ? '، أكبر عجز '.Money::display($cashier['worst']) : '' }}</span>
                                    @endif
                                </span>
                            </td>
                            <td data-label="الورديات">{{ $cashier['shifts'] }}</td>
                            <td data-label="الفواتير">{{ $cashier['sales'] }}</td>
                            <td data-label="نقد مستلم"><x-money :amount="$cashier['cash_in']" /></td>
                            <td data-label="تحويلات"><x-money :amount="$cashier['transfers']" /></td>
                            <td data-label="العجز" @class(['font-bold text-danger-ink' => bccomp($cashier['short'], '0', 2) > 0])><x-money :amount="$cashier['short']" /></td>
                            <td data-label="الزيادة"><x-money :amount="$cashier['over']" /></td>
                            <td data-label="الخصومات">
                                @if ($cashier['discounts'] > 0)
                                    <x-money :amount="$cashier['discounts_total']" /> في {{ Arabic::count($cashier['discounts'], 'فاتورة واحدة', 'فاتورتين', 'فواتير', 'فاتورة') }}
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    @if ($open->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="open">
            <h2 id="open" class="text-lg font-bold">مفتوحة لم تُعدّ</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($open as $line)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" wire:key="open-{{ $line['shift']->id }}">
                        <span>
                            {{ $line['shift']->user->name }}
                            <span class="block text-sm text-ink-muted">فُتحت {{ $line['shift']->opened_at->translatedFormat('l j F، H:i') }}، {{ $line['sales'] === 0 ? 'لا فواتير' : Arabic::count($line['sales'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }} حتى الآن</span>
                            @if ($line['shift']->wasOpenedLate())
                                <span class="block text-sm font-medium text-warning-ink">كُتب وقت الفتح باليد، وسُجّلت الساعة {{ $line['shift']->created_at->format('H:i') }}</span>
                            @endif
                        </span>
                        @if ($line['forgotten'])
                            <x-badge tone="danger">منسية من يوم سابق</x-badge>
                        @else
                            <x-badge tone="warning">مفتوحة</x-badge>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($closed->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="shifts">
            <h2 id="shifts" class="text-lg font-bold">الورديات</h2>
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">الوردية</th>
                        <th scope="col">المتوقع</th>
                        <th scope="col">المعدود</th>
                        <th scope="col">الفرق</th>
                        <th scope="col">المُسلَّم</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($closed as $line)
                        @php($shift = $line['shift'])
                        <tr wire:key="shift-{{ $shift->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    {{ $shift->user->name }}
                                    <span class="text-sm font-normal text-ink-muted">
                                        {{ $shift->opened_at->translatedFormat('l j F') }}،
                                        <span dir="ltr">{{ $shift->opened_at->format('H:i') }}–{{ $shift->closed_at->format('H:i') }}</span>،
                                        {{ $line['sales'] === 0 ? 'لا فواتير' : Arabic::count($line['sales'], 'فاتورة واحدة', 'فاتورتان', 'فواتير', 'فاتورة') }}
                                    </span>
                                    @if ($shift->wasOpenedLate())
                                        <span class="text-sm font-medium text-warning-ink">كُتب وقت الفتح باليد، وسُجّلت الساعة {{ $shift->created_at->format('H:i') }}</span>
                                    @endif
                                    @if ($shift->wasClosedLate())
                                        <span class="text-sm font-medium text-warning-ink">كُتب وقت الإغلاق باليد، وسُجّل {{ $shift->updated_at->translatedFormat('j F، H:i') }}{{ $line['closed_by_other'] ? '' : ': '.$shift->close_note }}</span>
                                    @endif
                                    @if ($line['closed_by_other'])
                                        <span class="text-sm font-medium text-warning-ink">أغلقها {{ $shift->closedBy?->name }}: {{ $shift->close_note }}</span>
                                    @endif
                                    @if ($line['handover'] !== null && bccomp($line['handover'], '0', 2) !== 0)
                                        <span class="text-sm font-medium text-warning-ink">
                                            فُتحت بـ{{ Money::display($shift->opening_cash) }}، والمتروك قبلها {{ Money::display(bcsub($shift->opening_cash, $line['handover'], 2)) }}
                                        </span>
                                    @endif
                                </span>
                            </td>
                            <td data-label="المتوقع"><x-money :amount="$shift->expected_cash" /></td>
                            <td data-label="المعدود"><x-money :amount="$shift->counted_cash" /></td>
                            <td data-label="الفرق">
                                @if (bccomp($shift->difference, '0', 2) === 0)
                                    <x-badge tone="success">مطابق</x-badge>
                                @else
                                    <span @class(['font-bold', 'text-danger-ink' => bccomp($shift->difference, '0', 2) < 0, 'text-success-ink' => bccomp($shift->difference, '0', 2) > 0])>
                                        {{ bccomp($shift->difference, '0', 2) < 0 ? 'عجز' : 'زيادة' }} <x-money :amount="ltrim($shift->difference, '-')" />
                                    </span>
                                @endif
                            </td>
                            <td data-label="المُسلَّم"><x-money :amount="$line['handed_over']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif
</div>
