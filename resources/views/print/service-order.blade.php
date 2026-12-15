@extends('print.layout')

@section('content')
    @include('print._header')
    <hr class="rule">

    <div class="center">
        <p class="strong">SERVICE ORDER</p>
        <p class="strong big">{{ $data['tracking_number'] }}</p>
        <div class="barcode">{!! $data['barcode'] !!}</div>
        @if ($data['priority'] === 'urgent')<p class="strong">URGENT</p>@endif
    </div>

    <div class="row"><span>Received</span><span>{{ $data['received_at'] }}</span></div>
    <div class="row"><span>Received by</span><span>{{ $data['received_by'] }}</span></div>
    @if ($data['claim_of'])
        <div class="row"><span>Warranty claim of</span><span>{{ $data['claim_of'] }}</span></div>
    @endif

    <p class="section-title">Customer</p>
    <p>{{ $data['customer']['full_name'] }}</p>
    <p>{{ $data['customer']['phone'] }}</p>

    <p class="section-title">Device</p>
    <p>{{ $data['device']['name'] }}@if ($data['device']['color']) ({{ $data['device']['color'] }})@endif</p>
    @if ($data['device']['imei'])<p>IMEI: {{ $data['device']['imei'] }}</p>@endif
    @if ($data['device']['serial_number'])<p>Serial: {{ $data['device']['serial_number'] }}</p>@endif
    @if ($data['accessories'])<p>Accessories: {{ $data['accessories'] }}</p>@endif
    <p>Passcode: {{ $data['has_passcode'] ? 'provided by customer' : 'not provided' }}</p>

    <p class="section-title">Problem reported</p>
    <p class="pre">{{ $data['reported_problem'] }}</p>
    @if ($data['device_condition'])
        <p class="section-title">Condition on arrival</p>
        <p class="pre">{{ $data['device_condition'] }}</p>
    @endif
    @if ($data['physical_damage'])
        <p class="section-title">Existing damage</p>
        <p class="pre">{{ $data['physical_damage'] }}</p>
    @endif

    <hr class="rule">
    <div class="row"><span>Estimate</span><span>{{ $data['money']['estimate'] }}</span></div>
    <div class="row"><span>Down payment</span><span>{{ $data['money']['down_payment'] }}</span></div>
    <div class="row strong"><span>Balance</span><span>{{ $data['money']['balance'] }}</span></div>
    @if ($data['due'])<div class="row"><span>Estimated ready</span><span>{{ $data['due'] }}</span></div>@endif
    @if ($data['warranty_days'] > 0)
        <p class="muted">Repair warranty: {{ $data['warranty_days'] }} days after release.</p>
    @endif

    <hr class="rule">
    <p class="section-title">Terms</p>
    <p class="pre muted">{{ $data['terms'] }}</p>

    <div class="signatures">
        <div>Customer signature</div>
        <div>Received by</div>
    </div>

    @if (! empty($data['receipt']['footer']))
        <p class="center muted pre" style="margin-top: 8px">{{ $data['receipt']['footer'] }}</p>
    @endif
@endsection
