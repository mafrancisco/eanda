@extends('print.layout')

@section('content')
    @include('print._header')
    <hr class="rule">

    <div class="center">
        <p class="strong">{{ $document === 'invoice' ? 'INVOICE' : 'RECEIPT' }}</p>
        <p class="strong big">{{ $data['number'] }}</p>
        @if ($data['barcode'])<div class="barcode">{!! $data['barcode'] !!}</div>@endif
        <p id="reprint-mark" class="strong reprint" @if (! $data['printed_before']) hidden @endif>REPRINT</p>
        @if ($data['voided'])<p class="strong void">VOIDED</p>@endif
        @if ($data['open'])<p class="muted">Not final. The repair is still in progress.</p>@endif
    </div>

    <div class="row"><span>Date</span><span>{{ $data['date'] }}</span></div>
    <div class="row"><span>Cashier</span><span>{{ $data['cashier'] }}</span></div>
    @if ($data['customer'])
        <div class="row"><span>Customer</span><span>{{ $data['customer']['full_name'] }}</span></div>
        @if ($document === 'invoice')
            @if ($data['customer']['phone'])<div class="row"><span>Phone</span><span>{{ $data['customer']['phone'] }}</span></div>@endif
            @if ($data['customer']['address'])<div class="row"><span>Address</span><span>{{ $data['customer']['address'] }}</span></div>@endif
        @endif
    @endif
    @if ($data['void'])
        <p class="muted">Voided {{ $data['void']['at'] }}: {{ $data['void']['reason'] }}</p>
    @endif

    <hr class="rule">
    @foreach ($data['items'] as $item)
        <div class="item">
            <div class="row"><span>{{ $item['description'] }}</span><span>{{ $item['line_total'] }}</span></div>
            <p class="muted">{{ $item['quantity'] }} × {{ $item['unit_price'] }}@if ($item['sku']) · {{ $item['sku'] }}@endif @if ($item['discount']) · discount {{ $item['discount'] }}@endif</p>
        </div>
    @endforeach

    <hr class="rule">
    <div class="row"><span>Subtotal</span><span>{{ $data['totals']['subtotal'] }}</span></div>
    @if ($data['totals']['discount'])
        <div class="row"><span>Discount</span><span>− {{ $data['totals']['discount'] }}</span></div>
        @if ($data['discount_reason'])<p class="muted">{{ $data['discount_reason'] }}</p>@endif
    @endif
    @if ($data['totals']['tax'])
        <div class="row"><span>Tax {{ $data['totals']['tax_included'] ? '(included)' : '' }}</span><span>{{ $data['totals']['tax'] }}</span></div>
    @endif
    <div class="row strong big-total"><span>Total</span><span>{{ $data['totals']['grand_total'] }}</span></div>

    @if ($data['payments'])
        <hr class="rule">
        @foreach ($data['payments'] as $payment)
            <div class="row @if ($payment['reversed']) reversed @endif">
                <span>{{ $payment['method'] }}@if ($payment['reference']) · {{ $payment['reference'] }}@endif</span><span>{{ $payment['amount'] }}</span>
            </div>
            @if ($payment['tendered'])<div class="row muted"><span>Cash handed over</span><span>{{ $payment['tendered'] }}</span></div>@endif
            @if ($payment['change'])<div class="row"><span>Change</span><span>{{ $payment['change'] }}</span></div>@endif
        @endforeach
    @endif
    @foreach ($data['refunds'] as $refund)
        <div class="row"><span>Refund {{ $refund['number'] }} · {{ $refund['method'] }}</span><span>− {{ $refund['amount'] }}</span></div>
    @endforeach

    @if (! $data['voided'])
        <div class="row"><span>Paid</span><span>{{ $data['totals']['paid'] }}</span></div>
        @if ($data['totals']['refunded'])<div class="row"><span>Refunded</span><span>− {{ $data['totals']['refunded'] }}</span></div>@endif
        @if ($data['totals']['owes'])
            <div class="row strong"><span>{{ $document === 'invoice' ? 'Amount due' : 'Balance' }}</span><span>{{ $data['totals']['balance'] }}</span></div>
        @endif
    @endif

    @if ($data['notes'])<p class="muted pre" style="margin-top: 6px">{{ $data['notes'] }}</p>@endif

    @if ($document === 'invoice' && ! empty($data['receipt']['terms']))
        <hr class="rule">
        <p class="section-title">Terms</p>
        <p class="pre muted">{{ $data['receipt']['terms'] }}</p>
    @endif
    @if (! empty($data['receipt']['footer']))
        <p class="center muted pre" style="margin-top: 8px">{{ $data['receipt']['footer'] }}</p>
    @endif
@endsection

@push('scripts')
    <style>
        .reprint { border: 2px solid #111; display: inline-block; padding: 1px 10px; margin: 4px 0; letter-spacing: .15em; }
        .void { color: #b91c1c; border: 2px solid #b91c1c; display: inline-block; padding: 1px 10px; margin: 4px 0; letter-spacing: .15em; }
        .reversed { text-decoration: line-through; color: var(--muted); }
        .big-total { font-size: 1.15em; margin-top: 2px; }
        .item .muted { font-size: .85em; }
    </style>
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            // The first real print is the original. Anything printed after that is a reprint, here or on a later visit.
            var printedBefore = @json($data['printed_before']);
            var mark = document.getElementById('reprint-mark');
            var url = @json(route('transactions.printed', $transaction));

            function token() {
                var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
                return m ? decodeURIComponent(m[1]) : '';
            }

            window.addEventListener('beforeprint', function () {
                if (printedBefore) { mark.hidden = false; }
                printedBefore = true;
                fetch(url, { method: 'POST', keepalive: true, headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': token(), 'X-Requested-With': 'XMLHttpRequest' } });
            });
        })();
    </script>
@endpush
