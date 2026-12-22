@extends('print.layout')

@section('content')
    <div class="center">
        <p class="strong big">PRINT TEST</p>
        <p class="muted">{{ $sizeLabel }} · {{ $date }}</p>
    </div>
    <hr class="rule">
    <p class="strong center">|&lt;&mdash;&mdash;&mdash; edge to edge &mdash;&mdash;&mdash;&gt;|</p>
    <p class="mono">0123456789012345678901234567890123456789</p>
    <p class="mono">ABCDEFGHIJKLMNOPQRSTUVWXYZ abcdefghij</p>
    <hr class="rule">
    <div class="row"><span>Left text</span><span>Right text</span></div>
    <div class="row strong"><span>Total</span><span>₱1,234.50</span></div>
    <hr class="rule">
    <p class="center muted">Sample barcode. Scan it back.</p>
    <div class="barcode">{!! $barcode !!}</div>
    <p class="center strong">{{ $code }}</p>
    <hr class="rule">
    <p class="center muted">If every line above is fully visible and the barcode scans back as {{ $code }}, this printer is set up.</p>
    <p class="center muted" style="margin-top: 10px">— end of test —</p>
@endsection

@push('scripts')
    <style>.mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .85em; overflow: hidden; white-space: nowrap; }</style>
@endpush
