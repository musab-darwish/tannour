@php
    use App\Support\Arabic;
    use App\Support\Money;

    $totals = $report['totals'];
    $frequency = fn ($payroll): string => match ($payroll->frequency) {
        App\Enums\PayFrequency::Daily => 'يومي',
        App\Enums\PayFrequency::Weekly => 'أسبوعي',
        App\Enums\PayFrequency::Monthly => 'شهري',
    };
    $range = fn ($payroll): string => $payroll->period_from->equalTo($payroll->period_to)
        ? $payroll->period_to->translatedFormat('j F')
        : $payroll->period_from->translatedFormat('j F').' – '.$payroll->period_to->translatedFormat('j F');
    $paidPeople = collect($report['workers'])->filter(fn ($row) => bccomp($row['net'], '0', 2) !== 0 || bccomp($row['wage'], '0', 2) !== 0);
    $advancePeople = collect($report['workers'])->filter(fn ($row) => bccomp($row['advanced'], '0', 2) > 0 || bccomp($row['owes'], '0', 2) !== 0);
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <x-report.tabs current="reports.workers" :from="$from" :to="$to" />

    <p class="text-ink-muted">
        الحضور من ورقة الحضور اليومية. المسير يُحسب للفترة التي تنتهي فيها فترته، والمصروف بتاريخ صرفه. السلف بتاريخ إعطائها، والمكافآت والخصومات باليوم الذي تخصه.
    </p>

    <x-report.period :period="$period" :presets="$presets" :print-href="route('reports.workers.print', ['from' => $from, 'to' => $to])" />

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">رواتب صُرفت في الفترة</p>
            <x-money :amount="$totals['paid']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">صافي مسيرات الفترة</p>
            <x-money :amount="$totals['net']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">سلف أُعطيت في الفترة</p>
            <x-money :amount="$totals['advanced']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">على العمال من سلف الآن</p>
            <x-money :amount="$totals['owed']" class="text-xl font-bold" />
        </div>
    </div>

    @if ($totals['unpaid_count'] > 0)
        <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">
            {{ Arabic::count($totals['unpaid_count'], 'مسير معتمد لم يُصرف بعد، صافيه', 'مسيران معتمدان لم يُصرفا بعد، صافيهما', 'مسيرات معتمدة لم تُصرف بعد، صافيها', 'مسيراً معتمداً لم يُصرف بعد، صافيها') }} {{ Money::display($totals['unpaid']) }} (من أي فترة).
        </p>
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="attendance">
        <h2 id="attendance" class="text-lg font-bold">الحضور</h2>
        @if ($report['workers'] === [])
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا عمال.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">العامل</th>
                        <th scope="col">حاضر</th>
                        <th scope="col">نصف يوم</th>
                        <th scope="col">إجازة</th>
                        <th scope="col">غائب</th>
                        <th scope="col">لم يُسجَّل</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['workers'] as $row)
                        <tr wire:key="attendance-{{ $row['worker']->id }}">
                            <td class="cell-title">
                                <span class="flex flex-wrap items-center gap-2">
                                    {{ $row['worker']->name }}
                                    <span class="text-sm font-normal text-ink-muted">{{ $row['worker']->job }}</span>
                                    @unless ($row['worker']->is_active)
                                        <x-badge tone="neutral">موقوف</x-badge>
                                    @endunless
                                </span>
                            </td>
                            <td data-label="حاضر">{{ $row['present'] }}</td>
                            <td data-label="نصف يوم">{{ $row['half'] }}</td>
                            <td data-label="إجازة">{{ $row['leave'] }}</td>
                            <td data-label="غائب" @class(['font-bold text-danger-ink' => $row['absent'] > 0])>{{ $row['absent'] }}</td>
                            <td data-label="لم يُسجَّل" @class(['font-bold text-warning-ink' => $row['unrecorded'] > 0])>
                                {{ $row['unrecorded'] }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            @if (collect($report['workers'])->sum('unrecorded') > 0)
                <p class="text-sm text-warning-ink">"لم يُسجَّل" أيام لم تُكتب فيها ورقة الحضور، وليست غياباً: لا تُدفع لصاحب الأجر اليومي أو بالساعة حتى تُسجَّل.</p>
            @endif
        @endif
    </section>

    <section class="flex flex-col gap-3" aria-labelledby="pay">
        <h2 id="pay" class="text-lg font-bold">الرواتب</h2>
        @if ($paidPeople->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا مسيرات في هذه الفترة.</p>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">العامل</th>
                        <th scope="col">الأجر</th>
                        <th scope="col">مكافآت</th>
                        <th scope="col">خصومات</th>
                        <th scope="col">سلف مستردة</th>
                        <th scope="col">الصافي</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($paidPeople as $row)
                        <tr wire:key="pay-{{ $row['worker']->id }}">
                            <td class="cell-title">{{ $row['worker']->name }}</td>
                            <td data-label="الأجر"><x-money :amount="$row['wage']" /></td>
                            <td data-label="مكافآت"><x-money :amount="$row['bonuses']" /></td>
                            <td data-label="خصومات"><x-money :amount="$row['deductions']" /></td>
                            <td data-label="سلف مستردة"><x-money :amount="$row['advances_back']" /></td>
                            <td data-label="الصافي" class="font-bold"><x-money :amount="$row['net']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    @if ($advancePeople->isNotEmpty())
        <section class="flex flex-col gap-3" aria-labelledby="advances">
            <h2 id="advances" class="text-lg font-bold">السلف</h2>
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">العامل</th>
                        <th scope="col">أُعطي في الفترة</th>
                        <th scope="col">عليه الآن</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($advancePeople as $row)
                        <tr wire:key="advance-{{ $row['worker']->id }}">
                            <td class="cell-title">{{ $row['worker']->name }}</td>
                            <td data-label="أُعطي في الفترة"><x-money :amount="$row['advanced']" /></td>
                            <td data-label="عليه الآن" @class(['font-bold' => bccomp($row['owes'], '0', 2) > 0])><x-money :amount="$row['owes']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif

    @if ($report['payrolls'] !== [])
        <section class="flex flex-col gap-3" aria-labelledby="payrolls">
            <h2 id="payrolls" class="text-lg font-bold">مسيرات الفترة</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($report['payrolls'] as $payroll)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" wire:key="payroll-{{ $payroll->id }}">
                        <a href="{{ route('payroll.show', $payroll) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">
                            مسير {{ $frequency($payroll) }}، {{ $range($payroll) }}
                        </a>
                        <span class="flex items-center gap-2">
                            <x-money :amount="$payroll->total_net" class="font-bold" />
                            <x-badge :tone="$payroll->status->tone()">{{ $payroll->status->label() }}</x-badge>
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($report['adjustments'] !== [])
        <section class="flex flex-col gap-3" aria-labelledby="adjustments">
            <h2 id="adjustments" class="text-lg font-bold">المكافآت والخصومات</h2>
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
                @foreach ($report['adjustments'] as $adjustment)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" wire:key="adjustment-{{ $adjustment->id }}">
                        <span>
                            {{ $adjustment->worker->name }}: {{ $adjustment->reason }}
                            <span class="block text-sm text-ink-muted">{{ $adjustment->applies_on->translatedFormat('l j F') }}</span>
                        </span>
                        <x-badge :tone="$adjustment->kind === App\Enums\AdjustmentKind::Bonus ? 'success' : 'danger'">
                            {{ $adjustment->kind->label() }} {{ Money::display($adjustment->amount) }}
                        </x-badge>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
