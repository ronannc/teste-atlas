<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Prazo da reserva temporária
    |--------------------------------------------------------------------------
    |
    | Quantos minutos um assento reservado fica "segurado" para o comprador confirmar a compra.
    | Passado esse prazo sem confirmação, o assento volta a ficar disponível. Vale para o sistema
    | todo (não é configurado por evento). Cada reserva grava o próprio `expires_at` na criação,
    | então mudar este valor não afeta reservas já em andamento.
    |
    */

    'ttl_minutes' => (int) env('RESERVATION_TTL_MINUTES', 10),

];
