@php
    $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $cell = function (array $c, $v) use ($money) {
        if ($v === null || $v === '') return '—';
        return match ($c['type']) {
            'money' => $money($v),
            'int' => number_format((int) $v),
            'decimal' => number_format((float) $v, 1),
            default => $v,
        };
    };
    $numeric = fn (array $c) => in_array($c['type'], ['money', 'int', 'decimal'], true);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <title>{{ $doc['title'] }} · {{ $doc['business'] }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 9pt; line-height: 1.35; }
        .toolbar { padding: 10px 16px; background: #f4f4f5; border-bottom: 1px solid #d4d4d8; font-family: Helvetica, Arial, sans-serif; font-size: 13px; }
        .toolbar a, .toolbar button { margin-right: 8px; padding: 5px 12px; border: 1px solid #a1a1aa; border-radius: 6px; background: #fff; color: #111; text-decoration: none; cursor: pointer; font: inherit; }
        .page { padding: {{ $pdf ? '0' : '16px 20px' }}; }
        .head { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .head td { vertical-align: top; padding: 0; }
        .business { font-size: 9pt; color: #555; text-transform: uppercase; letter-spacing: .06em; }
        h1 { margin: 2px 0 2px; font-size: 15pt; }
        .desc { color: #555; margin: 0; }
        .meta { text-align: right; color: #555; font-size: 8pt; }
        .filters { margin: 6px 0 10px; color: #333; }
        .filters span { margin-right: 14px; }
        .filters b { color: #111; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #18181b; color: #fff; text-align: left; font-weight: bold; padding: 4px 6px; font-size: 8pt; }
        table.data td { padding: 3px 6px; border-bottom: 1px solid #e4e4e7; vertical-align: top; }
        table.data tr:nth-child(even) td { background: #fafafa; }
        table.data .num { text-align: right; white-space: nowrap; }
        table.data tfoot td { font-weight: bold; border-top: 1.5px solid #111; border-bottom: none; background: #fff; }
        .summary { margin-top: 10px; border-collapse: collapse; }
        .summary td { padding: 2px 12px 2px 0; }
        .notes { margin-top: 10px; padding: 6px 8px; border: 1px solid #f59e0b; background: #fffbeb; }
        .cut { margin-top: 8px; color: #b45309; }
        .empty { padding: 18px; text-align: center; color: #777; border: 1px dashed #ccc; }
        @media print { .toolbar { display: none; } .page { padding: 0; } }
    </style>
</head>
<body>
    @unless ($pdf)
        <nav class="toolbar" aria-label="Print options">
            <button type="button" data-print>Print</button>
            <a href="{{ $backUrl }}">Back to the report</a>
        </nav>
    @endunless

    <div class="page">
        <table class="head">
            <tr>
                <td>
                    <div class="business">{{ $doc['business'] }}</div>
                    <h1>{{ $doc['title'] }}</h1>
                    <p class="desc">{{ $doc['description'] }}</p>
                </td>
                <td class="meta">Generated {{ $doc['generated_at'] }}<br>by {{ $doc['generated_by'] }}</td>
            </tr>
        </table>

        <div class="filters">
            @foreach ($doc['filters'] as $f)
                <span><b>{{ $f['label'] }}:</b> {{ $f['value'] }}</span>
            @endforeach
        </div>

        @if (empty($doc['rows']))
            <div class="empty">Nothing matches these filters.</div>
        @else
            <table class="data">
                <thead>
                    <tr>
                        @foreach ($doc['columns'] as $c)
                            <th class="{{ $numeric($c) ? 'num' : '' }}">{{ $c['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($doc['rows'] as $row)
                        <tr>
                            @foreach ($doc['columns'] as $c)
                                <td class="{{ $numeric($c) ? 'num' : '' }}">{{ $cell($c, $row[$c['key']] ?? null) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if (! empty($doc['totals']))
                    <tfoot>
                        <tr>
                            @foreach ($doc['columns'] as $i => $c)
                                <td class="{{ $numeric($c) ? 'num' : '' }}">
                                    @if (array_key_exists($c['key'], $doc['totals']))
                                        {{ $cell($c, $doc['totals'][$c['key']]) }}
                                    @elseif ($i === 0)
                                        Total
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
            @if (count($doc['rows']) >= \App\Reports\ReportDocument::MAX_PRINT_ROWS)
                <p class="cut">Only the first {{ number_format(\App\Reports\ReportDocument::MAX_PRINT_ROWS) }} rows are shown. Export to Excel for the rest. The totals cover every row.</p>
            @endif
        @endif

        @if (! empty($doc['summary']))
            <table class="summary">
                @foreach ($doc['summary'] as $s)
                    <tr><td>{{ $s['label'] }}</td><td class="num"><b>{{ $s['type'] === 'money' ? $money($s['value']) : $s['value'] }}</b></td></tr>
                @endforeach
            </table>
        @endif

        @foreach ($doc['notes'] as $note)
            <div class="notes">{{ $note }}</div>
        @endforeach
    </div>
    {{-- No inline handlers: the Content-Security-Policy only runs scripts that carry the page's nonce. --}}
    <script nonce="{{ Vite::cspNonce() }}">
        document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
    </script>
</body>
</html>
