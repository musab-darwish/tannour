@php
    use App\Enums\AdjustmentKind;
    use App\Support\Money;
    use App\Support\Numbers;

    $shekel = fn (string $amount): string => Money::format($amount).' شيكل';
    $days = fn ($item): string => collect([
        'حاضر' => $item->days_present, 'نصف يوم' => $item->days_half, 'إجازة' => $item->days_leave,
        'غائب' => $item->days_absent, 'بلا حضور مسجل' => $item->days_unrecorded,
    ])->filter()->map(fn ($count, $label) => $label.' '.$count)
        ->when(bccomp((string) $item->hours, '0', 2) > 0, fn ($parts) => $parts->push(Numbers::trimDecimal($item->hours).' ساعة'))
        ->implode('، ') ?: 'لا أيام';
@endphp

<x-print-sheet :title="'قسائم مسير '.$payroll->label()" :bakery="$bakery" :has-logo="$hasLogo" :headed="false">
    {{-- Two to a page, a dashed line to cut between them; each stands alone once cut. --}}
    <style>
        .pair { break-after: page; }
        .pair:last-child { break-after: auto; }
        .slip { break-inside: avoid; min-height: 125mm; display: flex; flex-direction: column; gap: 2mm; }
        .slip + .slip { border-top: 1px dashed #000; margin-top: 6mm; padding-top: 6mm; }
        .slip .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 6mm; border-bottom: 2px solid #000; padding-bottom: 2mm; }
        .slip .top img { max-height: 12mm; }
        .slip .net td { border-top: 1.5px solid #000; border-bottom: 0; font-weight: 700; font-size: 14px; }
        .slip .sign { margin-top: auto; padding-top: 6mm; display: flex; justify-content: space-between; gap: 6mm; }
        .slip .sign span { flex: 1; border-bottom: 1px solid #000; }
        .slip td.amount { text-align: end; white-space: nowrap; }
    </style>

    @foreach ($items->chunk(2) as $pair)
        <div class="pair">
            @foreach ($pair as $item)
                <article class="slip">
                    <div class="top">
                        <div>
                            <h1>قسيمة راتب</h1>
                            <p style="font-weight: 700">{{ $item->worker->name }}<span class="muted">، {{ $item->worker->job }}</span></p>
                            <p>مسير {{ $payroll->label() }}</p>
                        </div>
                        <div style="text-align: end">
                            @if ($hasLogo)
                                <img src="{{ route('branding.logo') }}" alt="">
                            @endif
                            <p style="font-weight: 700">{{ $bakery['bakery_name'] }}</p>
                            @if ($bakery['bakery_phone'])
                                <p class="ltr">{{ $bakery['bakery_phone'] }}</p>
                            @endif
                        </div>
                    </div>

                    <p>{{ $days($item) }}</p>

                    <table>
                        <tbody>
                            <tr>
                                <td>أجر الحضور</td>
                                <td class="amount">{{ $shekel($item->wage) }}</td>
                            </tr>
                            @foreach ($item->adjustments->sortBy(fn ($adjustment) => $adjustment->kind->value) as $adjustment)
                                <tr>
                                    <td>{{ $adjustment->kind->label() }}: {{ $adjustment->reason }} <span class="muted">({{ $adjustment->applies_on->translatedFormat('j F') }})</span></td>
                                    <td class="amount">{{ $adjustment->kind === AdjustmentKind::Deduction ? '−' : '+' }} {{ $shekel($adjustment->amount) }}</td>
                                </tr>
                            @endforeach
                            @foreach ($item->advanceDeductions as $deduction)
                                <tr>
                                    <td>
                                        قسط سلفة {{ $shekel($deduction->advance->amount) }} <span class="muted">({{ $deduction->advance->given_on->translatedFormat('j F') }})</span>
                                        @if (bccomp($deduction->amount, $deduction->due, 2) < 0)
                                            <span class="muted">، المستحق {{ $shekel($deduction->due) }} ولم يتسع الأجر</span>
                                        @endif
                                    </td>
                                    <td class="amount">− {{ $shekel($deduction->amount) }}</td>
                                </tr>
                            @endforeach
                            <tr class="net">
                                <td>الصافي</td>
                                <td class="amount">{{ $shekel($item->net) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    @if (bccomp($owed[$item->worker_id], '0', 2) > 0)
                        <p>بقي عليه من السلف بعد هذا المسير: <strong>{{ $shekel($owed[$item->worker_id]) }}</strong></p>
                    @endif

                    <p class="muted">
                        @if ($payment)
                            صُرف في {{ $payment->spent_on->translatedFormat('j F Y') }}، {{ $payment->methodLabel() }}.
                        @elseif ($payroll->isPaid())
                            صُرف في {{ $payroll->paid_at?->timezone(config('app.timezone'))->translatedFormat('j F Y') }}.
                        @else
                            لم يُصرف بعد.
                        @endif
                    </p>

                    <div class="sign">
                        <p>استلمت المبلغ أعلاه:</p>
                        <span></span>
                        <p>التاريخ:</p>
                        <span></span>
                    </div>
                </article>
            @endforeach
        </div>
    @endforeach
</x-print-sheet>
