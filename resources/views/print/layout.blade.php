<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} {{ $reference }}</title>
    <style>
        :root { --ink: #111; --muted: #555; }
        * { box-sizing: border-box; }
        /* A class that sets display must not undo the hidden attribute (the REPRINT mark relies on it). */
        [hidden] { display: none !important; }
        body { margin: 0; background: #e5e7eb; color: var(--ink); font-family: "Helvetica Neue", Arial, sans-serif; line-height: 1.35; }
        .toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: center; padding: 12px; background: #fff; border-bottom: 1px solid #d1d5db; font-size: 14px; }
        .toolbar a, .toolbar button { padding: 6px 12px; border: 1px solid #9ca3af; border-radius: 6px; background: #fff; color: inherit; text-decoration: none; cursor: pointer; font: inherit; }
        .toolbar .active { background: #111; color: #fff; border-color: #111; }
        .sheet { margin: 16px auto; background: #fff; padding: 4mm; box-shadow: 0 1px 6px rgba(0, 0, 0, .2); }
        h1, h2, p { margin: 0; }
        .center { text-align: center; }
        .muted { color: var(--muted); }
        .strong { font-weight: 700; }
        .big { font-size: 1.5em; letter-spacing: .02em; }
        .rule { border: 0; border-top: 1px dashed #777; margin: 6px 0; }
        .row { display: flex; justify-content: space-between; gap: 8px; }
        .row > :last-child { text-align: right; }
        .section-title { margin: 8px 0 2px; font-weight: 700; text-transform: uppercase; font-size: .85em; letter-spacing: .04em; }
        .barcode { margin: 6px auto 2px; }
        .barcode svg { display: block; width: 100%; height: 14mm; }
        .logo { display: block; margin: 0 auto 4px; max-width: 60%; max-height: 16mm; }
        .signatures { display: flex; gap: 12mm; margin-top: 14mm; }
        .signatures > div { flex: 1; border-top: 1px solid #000; padding-top: 2px; text-align: center; font-size: .85em; }
        .cut { margin: 10px 0 0; text-align: center; color: var(--muted); letter-spacing: .2em; font-size: .8em; }
        .pre { white-space: pre-line; }

        @if ($size === '58mm')
            @page { size: 58mm auto; margin: 2mm; }
            .sheet { width: 54mm; font-size: 8.5pt; }
        @elseif ($size === '80mm')
            @page { size: 80mm auto; margin: 3mm; }
            .sheet { width: 74mm; font-size: 9.5pt; }
        @else
            @page { size: A4; margin: 14mm; }
            .sheet { width: 182mm; padding: 0; font-size: 11pt; background: #fff; }
            .sheet-inner { padding: 8mm; }
        @endif

        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { margin: 0; box-shadow: none; }
            @if ($size === '58mm') .sheet { width: 100%; padding: 0; } @endif
            @if ($size === '80mm') .sheet { width: 100%; padding: 0; } @endif
            @if ($size === 'a4') .sheet { width: 100%; } @endif
        }
    </style>
</head>
<body>
    <nav class="toolbar" aria-label="Print options">
        @foreach (['58mm' => '58 mm', '80mm' => '80 mm', 'a4' => 'A4'] as $value => $label)
            <a href="{{ $sizeUrls[$value] }}" class="{{ $size === $value ? 'active' : '' }}">{{ $label }}</a>
        @endforeach
        <button type="button" data-print>Print</button>
        <a href="{{ $backUrl }}">{{ $backLabel }}</a>
    </nav>

    <main class="sheet">
        <div class="sheet-inner">
            @yield('content')
        </div>
    </main>
    @stack('scripts')
    {{-- No inline handlers: the Content-Security-Policy only runs scripts that carry the page's nonce. --}}
    <script nonce="{{ Vite::cspNonce() }}">
        document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
    </script>
</body>
</html>
