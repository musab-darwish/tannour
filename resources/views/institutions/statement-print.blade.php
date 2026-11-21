@php
    use App\Support\Money;

    // The printed statement says "شيكل", like every printed document.
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $standing = fn (string $balance): string => bccomp($balance, '0', 2) > 0
        ? 'عليها '.$amount($balance)
        : (bccomp($balance, '0', 2) < 0 ? 'لها '.$amount(bcmul($balance, '-1', 2)) : $amount('0.00'));
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>كشف حساب {{ $institution->name }}</title>
        @fonts
        @vite(['resources/css/app.css'])

        {{-- A4, black on white, a table that repeats its header on every page. --}}
        <style>
            @page { size: A4; margin: 14mm 12mm; }

            html, body { background: #fff; color: #000; }

            .sheet { max-width: 186mm; margin: 0 auto; font-size: 12px; line-height: 1.5; }
            .sheet header { display: flex; justify-content: space-between; align-items: flex-start; gap: 8mm; border-bottom: 2px solid #000; padding-bottom: 3mm; margin-bottom: 4mm; }
            .sheet h1 { font-size: 18px; font-weight: 700; }
            .sheet h2 { font-size: 15px; font-weight: 700; margin-bottom: 2mm; }
            .sheet img { max-width: 30mm; max-height: 18mm; filter: grayscale(1); }
            .sheet .ltr { direction: ltr; unicode-bidi: isolate; }
            .sheet .figures { display: grid; grid-template-columns: repeat(4, 1fr); gap: 2mm; border: 1px solid #000; padding: 2mm 3mm; margin-bottom: 4mm; }
            .sheet .figures dt { font-size: 11px; }
            .sheet .figures dd { font-weight: 700; font-size: 13px; }
            .sheet table { width: 100%; border-collapse: collapse; }
            .sheet thead { display: table-header-group; }
            .sheet th, .sheet td { border-bottom: 1px solid #999; padding: 1.5mm 1.5mm; text-align: start; vertical-align: top; }
            .sheet th { border-bottom: 1.5px solid #000; font-weight: 700; }
            .sheet tr { break-inside: avoid; }
            .sheet .muted { color: #555; }
            .sheet .struck { text-decoration: line-through; }
            .sheet .closing td { border-top: 1.5px solid #000; border-bottom: 0; font-weight: 700; }
            .sheet footer { margin-top: 5mm; font-size: 11px; }

            @media screen {
                html { background: #e5e5e5; }
                body { padding: 16px; }
                .sheet { background: #fff; padding: 12mm; box-shadow: 0 1px 3px rgb(0 0 0 / 0.15); }
            }
        </style>
    </head>
    <body class="font-sans">
        <main class="sheet">
            <header>
                <div>
                    <h1>كشف حساب: {{ $institution->name }}</h1>
                    <p>من {{ $period['from']->translatedFormat('j F Y') }} إلى {{ $period['to']->translatedFormat('j F Y') }}</p>
                    <p class="muted">طُبع {{ now()->translatedFormat('j F Y، H:i') }}</p>
                </div>
                <div style="text-align: end">
                    @if ($hasLogo)
                        <img src="{{ route('branding.logo') }}" alt="">
                    @endif
                    <p style="font-weight: 700">{{ $bakery['bakery_name'] }}</p>
                    @if ($bakery['bakery_address'])
                        <p>{{ $bakery['bakery_address'] }}</p>
                    @endif
                    @if ($bakery['bakery_phone'])
                        <p class="ltr">{{ $bakery['bakery_phone'] }}</p>
                    @endif
                </div>
            </header>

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
        </main>

        {{-- Print once the page, its logo and its fonts have loaded. --}}
        <script>
            window.addEventListener('load', () => document.fonts.ready.then(() => window.print()));
        </script>
    </body>
</html>
