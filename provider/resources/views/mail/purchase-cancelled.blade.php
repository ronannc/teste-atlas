<h1>Sua compra foi cancelada</h1>

<p>Evento: <strong>{{ $data['event_name'] }}</strong></p>
@if (! empty($data['venue']))
    <p>Local: {{ $data['venue'] }}</p>
@endif
@if (! empty($data['starts_at']))
    <p>Início: {{ $data['starts_at'] }}</p>
@endif
<p>Os assentos foram liberados para venda.</p>
