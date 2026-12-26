@props([
    'title',
    // The bakery's details: an invoice's own snapshot, or the settings today.
    'bakery',
    'hasLogo' => false,
])

{{--
    The 80 mm thermal paper every printed document shares (invoices,
    withdrawal slips): the bakery's header, then the slot. The page prints
    itself once loaded; the screens load it in a hidden frame.
--}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $title }}</title>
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
            .receipt .amount { white-space: nowrap; }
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
            {{ $before ?? '' }}

            <header style="text-align: center">
                @if ($hasLogo)
                    <img src="{{ route('branding.logo') }}" alt="">
                @endif
                <p style="font-size: 17px; font-weight: 700">{{ $bakery['bakery_name'] }}</p>
                @if ($bakery['bakery_address'] ?? null)
                    <p>{{ $bakery['bakery_address'] }}</p>
                @endif
                @if ($bakery['bakery_phone'] ?? null)
                    <p class="ltr">{{ $bakery['bakery_phone'] }}</p>
                @endif
            </header>

            <hr>

            {{ $slot }}

            <hr>

            <p style="text-align: center">شكراً لكم</p>
        </main>

        {{-- Print once the page, its logo and its fonts have loaded. --}}
        <script>
            window.addEventListener('load', () => document.fonts.ready.then(() => window.print()));
        </script>
    </body>
</html>
