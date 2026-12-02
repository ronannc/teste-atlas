<h1>{{ count($data['tickets']) > 1 ? 'Seus ingressos estão confirmados' : 'Seu ingresso está confirmado' }}</h1>

<p>Evento: <strong>{{ $data['event_name'] }}</strong></p>
@if (! empty($data['venue']))
    <p>Local: {{ $data['venue'] }}</p>
@endif
@if (! empty($data['starts_at']))
    <p>Início: {{ $data['starts_at'] }}</p>
@endif
<ul>
    @foreach ($data['tickets'] as $ticket)
        <li>
            @if (! empty($ticket['sector_name']))
                {{ $ticket['sector_name'] }} -
            @endif
            @if (! empty($ticket['label']))
                assento {{ $ticket['label'] }} -
            @endif
            código do ingresso: <strong>{{ $ticket['code'] }}</strong>
        </li>
    @endforeach
</ul>
