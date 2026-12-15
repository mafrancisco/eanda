@extends('print.layout')

@section('content')
    @include('print._header')
    <hr class="rule">

    <div class="center">
        <p class="strong">CLAIM STUB</p>
        <p class="strong big">{{ $data['tracking_number'] }}</p>
        <div class="barcode">{!! $data['barcode'] !!}</div>
    </div>

    <div class="row"><span>Customer</span><span>{{ $data['customer']['full_name'] }}</span></div>
    <div class="row"><span>Device</span><span>{{ $data['device']['name'] }}</span></div>
    @if ($data['device']['imei'])<div class="row"><span>IMEI</span><span>{{ $data['device']['imei'] }}</span></div>@endif
    <div class="row"><span>Received</span><span>{{ $data['received_at'] }}</span></div>
    @if ($data['due'])<div class="row"><span>Estimated ready</span><span>{{ $data['due'] }}</span></div>@endif
    <div class="row strong"><span>Balance due</span><span>{{ $data['money']['balance'] }}</span></div>

    <hr class="rule">
    <p class="strong">Bring this stub, or tell us the job number, when you collect your device.</p>
    <p class="pre muted" style="margin-top: 4px">{{ $data['terms'] }}</p>

    <p class="cut" aria-hidden="true">✂ - - - - - - - - - -</p>
@endsection
