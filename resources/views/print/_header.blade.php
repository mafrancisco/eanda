<header class="center">
    @if ($data['logo_url'])
        <img src="{{ $data['logo_url'] }}" alt="" class="logo">
    @endif
    <h1 class="strong">{{ $data['business']['legal_name'] ?: $data['business']['name'] }}</h1>
    @if (! empty($data['business']['legal_name']) && $data['business']['legal_name'] !== $data['business']['name'])
        <p class="muted">{{ $data['business']['name'] }}</p>
    @endif
    @if ($data['branch']['name'])
        <p>{{ $data['branch']['name'] }}@if ($data['branch']['phone']) · {{ $data['branch']['phone'] }}@endif</p>
        @if ($data['branch']['address'])<p class="muted">{{ $data['branch']['address'] }}</p>@endif
    @elseif ($data['business']['phone'])
        <p>{{ $data['business']['phone'] }}</p>
    @endif
    @if ($data['receipt']['show_registration'] && ! empty($data['business']['registration']['tin']))
        <p class="muted">TIN {{ $data['business']['registration']['tin'] }}</p>
    @endif
    @if (! empty($data['receipt']['header']))
        <p class="pre">{{ $data['receipt']['header'] }}</p>
    @endif
</header>
