@props(['title', 'bakery', 'hasLogo', 'headed' => true])

{{-- A document on A4 that prints itself: the bakery's name and logo, then the content. Not headed: the content brings its own (payslips, each cut apart). --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $title }}</title>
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
            .sheet section { margin-bottom: 5mm; }
            .sheet h2 { break-after: avoid; }
            .sheet footer { margin-top: 5mm; font-size: 11px; }

            @media screen {
                html { background: #e5e5e5; }
                body { padding: 16px; }
                .sheet { background: #fff; padding: 12mm; box-shadow: 0 1px 3px rgb(0 0 0 / 0.15); overflow-x: auto; }
            }

            {{-- Read on a phone before printing: a wide table scrolls inside the sheet, not the page. --}}
            @media screen and (max-width: 640px) {
                body { padding: 8px; }
                .sheet { padding: 4mm; }
            }
        </style>
    </head>
    <body class="font-sans">
        <main class="sheet">
            @if ($headed)
                <header>
                    <div>
                        {{ $heading }}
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
            @endif

            {{ $slot }}
        </main>

        {{-- Print once the page, its logo and its fonts have loaded. --}}
        <script>
            window.addEventListener('load', () => document.fonts.ready.then(() => window.print()));
        </script>
    </body>
</html>
