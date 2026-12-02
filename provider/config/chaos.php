<?php

/*
|--------------------------------------------------------------------------
| Instabilidade proposital do provedor
|--------------------------------------------------------------------------
|
| O provedor simula um serviço de terceiros ruim: às vezes demora, às vezes
| falha e às vezes entrega o mesmo e-mail mais de uma vez. As taxas vão de
| 0 (nunca) a 1 (sempre). Para um provedor estável, use CHAOS_ENABLED=false.
|
*/

return [

    'enabled' => (bool) env('CHAOS_ENABLED', true),

    // Chance de responder 500/503 sem enviar o e-mail.
    'failure_rate' => (float) env('CHAOS_FAILURE_RATE', 0.3),

    // Chance de enviar o mesmo e-mail duas vezes (o chamador recebe um único 200).
    'duplicate_rate' => (float) env('CHAOS_DUPLICATE_RATE', 0.2),

    // Latência normal de toda chamada, em milissegundos (sorteada entre mín. e máx.).
    'latency_ms' => [
        'min' => (int) env('CHAOS_LATENCY_MIN_MS', 100),
        'max' => (int) env('CHAOS_LATENCY_MAX_MS', 800),
    ],

    // Chance de a chamada cair num pico de lentidão, e a faixa dessa lentidão.
    'slow_rate' => (float) env('CHAOS_SLOW_RATE', 0.2),
    'slow_ms' => [
        'min' => (int) env('CHAOS_SLOW_MIN_MS', 5000),
        'max' => (int) env('CHAOS_SLOW_MAX_MS', 12000),
    ],

];
