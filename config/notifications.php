<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Provedor de notificação
    |--------------------------------------------------------------------------
    |
    | Segundo serviço, instável de propósito, em outro container. A API fala com ele pelo nome do serviço na rede
    | do Docker (nunca localhost nem IP fixo). O tempo limite é o TOTAL da chamada (conexão inclusa) e é curto de propósito: o provedor é síncrono e os
    | picos de lentidão (5 a 12 s) devem estourá-lo, em vez de prender o worker.
    |
    */

    'provider_url' => env('NOTIFICATION_PROVIDER_URL', 'http://provider:8080'),

    'timeout_seconds' => (int) env('NOTIFICATION_TIMEOUT_SECONDS', 3),

    /*
    |--------------------------------------------------------------------------
    | Tentativas
    |--------------------------------------------------------------------------
    |
    | Quantas chamadas ao provedor uma notificação pode gastar antes de virar `failed`, e quanto esperar depois de
    | cada falha (a lista é percorrida pelo número da tentativa; passando do fim, vale o último valor).
    |
    */

    'max_attempts' => (int) env('NOTIFICATION_MAX_ATTEMPTS', 6),

    'backoff_seconds' => array_map('intval', explode(',', (string) env('NOTIFICATION_BACKOFF_SECONDS', '10,30,120,600,1800'))),

    /*
    |--------------------------------------------------------------------------
    | Circuit breaker
    |--------------------------------------------------------------------------
    |
    | Com o provedor fora do ar a API não fica chamando-o a cada nova compra. O circuito abre com `threshold`
    | falhas seguidas (tempo limite, conexão ou 5xx), ou na hora com um 503 que traga `Retry-After` (modo "fora do
    | ar"). Fica aberto por `cooldown_seconds` (ou pelo `Retry-After`, até `max_open_seconds`); depois, uma única
    | chamada de prova decide se ele fecha ou reabre.
    |
    */

    'breaker' => [
        'threshold' => (int) env('NOTIFICATION_BREAKER_THRESHOLD', 5),
        'cooldown_seconds' => (int) env('NOTIFICATION_BREAKER_COOLDOWN_SECONDS', 60),
        'max_open_seconds' => (int) env('NOTIFICATION_BREAKER_MAX_OPEN_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Varredura
    |--------------------------------------------------------------------------
    |
    | A rotina `notifications:dispatch-pending` (a cada minuto) redespacha o job de quem continua pendente e atrasado
    | mais que isto, em segundos: despacho que se perdeu (fila fora do ar, Redis reiniciado, worker que morreu).
    |
    */

    'sweep_grace_seconds' => (int) env('NOTIFICATION_SWEEP_GRACE_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Fila
    |--------------------------------------------------------------------------
    |
    | Fila própria do job de envio. O worker escuta `notifications` e `default`.
    |
    */

    'queue' => env('NOTIFICATION_QUEUE', 'notifications'),

];
