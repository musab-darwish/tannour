@php
    use App\Support\Money;
    use App\Support\Numbers;

    // The printed invoice always says "شيكل": some thermal printers cannot print ₪.
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $payment = $invoice->payments->first();
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>فاتورة {{ $invoice->number }}</title>
        @fonts
        @vite(['resources/css/app.css'])

        {{--
            80 mm paper with about 72 mm printable. Pure black on white:
            a thermal printer has no greys, and thin light text fades away.
        --}}
        <style>
            @page { size: 80mm auto; margin: 0; }

            html, body { background: #fff; color: #000; }

            .receipt {
                width: 72mm;
                margin: 0 auto;
                padding: 4mm 0 8mm;
                font-size: 12.5px;
                line-height: 1.5;
            }

            .receipt hr { border: 0; border-top: 1px dashed #000; margin: 2.5mm 0; }
            .receipt .row { display: flex; justify-content: space-between; gap: 2mm; }
            .receipt .ltr { direction: ltr; unicode-bidi: isolate; }
            .receipt .copy { border: 2px solid #000; text-align: center; font-weight: 700; font-size: 15px; padding: 1mm; margin-bottom: 2.5mm; }
            .receipt .total { font-size: 18px; font-weight: 700; }
            .receipt img { display: block; max-width: 30mm; max-height: 20mm; margin: 0 auto 2mm; filter: grayscale(1); }

            /* On screen (a preview, or an error before printing): a paper strip on grey. */
            @media screen {
                html { background: #e5e5e5; }
                body { padding: 16px 0; }
                .receipt { background: #fff; padding-inline: 4mm; box-shadow: 0 1px 3px rgb(0 0 0 / 0.15); }
            }
        </style>
    </head>
    <body class="font-sans">
        <main class="receipt">
            @if ($copyNumber > 0)
                <p class="copy">نسخة رقم {{ $copyNumber }}، وليست فاتورة جديدة</p>
            @endif

            @if ($invoice->isCancelled())
                <p class="copy">ملغاة</p>
            @endif

            <header style="text-align: center">
                @if ($hasLogo)
                    <img src="{{ route('branding.logo') }}" alt="">
                @endif
                <p style="font-size: 17px; font-weight: 700">{{ $invoice->issuer['bakery_name'] }}</p>
                @if ($invoice->issuer['bakery_address'] ?? null)
                    <p>{{ $invoice->issuer['bakery_address'] }}</p>
                @endif
                @if ($invoice->issuer['bakery_phone'] ?? null)
                    <p class="ltr">{{ $invoice->issuer['bakery_phone'] }}</p>
                @endif
            </header>

            <hr>

            <div class="row"><span>فاتورة رقم</span><span style="font-weight: 700">{{ $invoice->number }}</span></div>
            <div class="row"><span>التاريخ</span><span class="ltr">{{ $invoice->issued_at->format('Y-m-d H:i') }}</span></div>
            <div class="row"><span>الكاشير</span><span>{{ $invoice->issuedBy->name }}</span></div>

            <hr>

            @foreach ($invoice->items as $item)
                <div>
                    <p style="font-weight: 700">{{ $item->description }}</p>
                    <div class="row">
                        <span>
                            <span class="ltr">{{ Numbers::trimDecimal($item->quantity) }}</span> {{ $item->unit->symbol() }}
                            × {{ Money::format($item->unit_price) }}
                        </span>
                        <span>{{ $amount($item->total) }}</span>
                    </div>
                </div>
            @endforeach

            <hr>

            @if (bccomp($invoice->discount, '0', 2) !== 0 || bccomp($invoice->rounding, '0', 2) !== 0)
                <div class="row"><span>المجموع</span><span>{{ $amount($invoice->subtotal) }}</span></div>
            @endif
            @if (bccomp($invoice->discount, '0', 2) !== 0)
                <div class="row"><span>الخصم</span><span>− {{ $amount($invoice->discount) }}</span></div>
            @endif
            @if (bccomp($invoice->rounding, '0', 2) !== 0)
                <div class="row"><span>التقريب</span><span class="ltr">{{ Money::format($invoice->rounding) }}</span></div>
            @endif

            <div class="row total"><span>الإجمالي</span><span>{{ $amount($invoice->total) }}</span></div>

            @if ($payment)
                <hr>
                <div class="row"><span>الدفع</span><span>{{ $payment->methodLabel() }}</span></div>
                @if ($payment->reference)
                    <div class="row"><span>رقم الحوالة</span><span class="ltr">{{ $payment->reference }}</span></div>
                @endif
            @endif

            <hr>

            <p style="text-align: center">شكراً لكم</p>
        </main>

        {{-- Print once the page, its logo and its fonts have loaded. --}}
        <script>
            window.addEventListener('load', () => document.fonts.ready.then(() => window.print()));
        </script>
    </body>
</html>
