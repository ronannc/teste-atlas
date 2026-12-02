<h1>Seu ingresso está confirmado</h1>

<p>Evento: <strong>{{ $data['event_name'] }}</strong></p>
@if (! empty($data['venue']))
    <p>Local: {{ $data['venue'] }}</p>
@endif
@if (! empty($data['starts_at']))
    <p>Início: {{ $data['starts_at'] }}</p>
@endif
<p>Código do ingresso: <strong>{{ $data['ticket_code'] }}</strong></p>
