@php
    use App\Support\Money;

    // The printed statement says "شيكل", like every printed document.
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $standing = fn (string $balance): string => bccomp($balance, '0', 2) > 0
        ? 'عليها '.$amount($balance)
        : (bccomp($balance, '0', 2) < 0 ? 'لها '.$amount(bcmul($balance, '-1', 2)) : $amount('0.00'));
@endphp

<x-print-sheet :title="'كشف حساب '.$institution->name" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:heading>
        <h1>كشف حساب: {{ $institution->name }}</h1>
        <p>من {{ $period['from']->translatedFormat('j F Y') }} إلى {{ $period['to']->translatedFormat('j F Y') }}</p>
    </x-slot>

    <dl class="figures">
        <div><dt>عليها الآن</dt><dd>{{ $amount($debt['owed']) }}</dd></div>
        <div><dt>منها متأخر</dt><dd>{{ $amount($debt['overdue']) }}</dd></div>
        <div><dt>لها رصيد دائن</dt><dd>{{ $amount($credit['available']) }}</dd></div>
        <div><dt>بانتظار التأكيد</dt><dd>{{ $amount($waiting) }}</dd></div>
    </dl>

    <table>
        <thead>
            <tr>
                <th>التاريخ</th>
                <th>البيان</th>
                <th>فواتير ومردود</th>
                <th>دفعات</th>
                <th>الرصيد بعدها</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="ltr">—</td>
                <td>الرصيد المنقول من قبل {{ $period['from']->translatedFormat('j F Y') }}</td>
                <td></td>
                <td></td>
                <td>{{ $standing($statement['opening']) }}</td>
            </tr>
            @foreach ($statement['entries'] as $entry)
                <tr @class(['muted' => ! $entry['counted']])>
                    <td class="ltr">{{ $entry['at']->format('Y-m-d') }}</td>
                    <td>
                        @if ($entry['kind'] === 'invoice')
                            فاتورة {{ $entry['invoice']->number }}
                            @if ($entry['invoice']->isCancelled())
                                (ملغاة، لا تُحسب)
                            @elseif ($entry['invoice']->due_date)
                                ، تستحق <span class="ltr">{{ $entry['invoice']->due_date->format('Y-m-d') }}</span>
                            @endif
                        @elseif ($entry['kind'] === 'payment')
                            دفعة: {{ $entry['payment']->methodLabel() }}
                            @if ($entry['payment']->reference)
                                <span class="ltr">{{ $entry['payment']->reference }}</span>
                            @endif
                            @unless ($entry['counted'])
                                (بانتظار التأكيد، لا تُحسب)
                            @endunless
                        @else
                            ردّ لها: {{ $entry['payment']->methodLabel() }}
                        @endif
                    </td>
                    <td @class(['struck' => ! $entry['counted'] && bccomp($entry['charge'], '0', 2) > 0])>{{ bccomp($entry['charge'], '0', 2) > 0 ? $amount($entry['charge']) : '' }}</td>
                    <td>{{ bccomp($entry['paid'], '0', 2) > 0 ? $amount($entry['paid']) : '' }}</td>
                    <td>{{ $standing($entry['balance']) }}</td>
                </tr>
            @endforeach
            <tr class="closing">
                <td></td>
                <td>الرصيد في {{ $period['to']->translatedFormat('j F Y') }}</td>
                <td></td>
                <td></td>
                <td>{{ $standing($statement['closing']) }}</td>
            </tr>
        </tbody>
    </table>

    @if (! empty($bakery['transfer_accounts']))
        <footer>
            <h2>للدفع بالتحويل</h2>
            @foreach ($bakery['transfer_accounts'] as $account)
                <p>{{ $account['name'] }}: <span class="ltr" style="font-weight: 700">{{ $account['number'] }}</span>@if ($account['holder']) ، باسم {{ $account['holder'] }}@endif</p>
            @endforeach
        </footer>
    @endif
</x-print-sheet>
