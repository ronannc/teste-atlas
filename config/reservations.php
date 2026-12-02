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

    /*
    |--------------------------------------------------------------------------
    | Prazo para o cliente cancelar uma compra confirmada
    |--------------------------------------------------------------------------
    |
    | Quantos dias antes de `starts_at` o cliente ainda pode cancelar. Com 0, vale até o início do
    | evento; com 1, até 24 horas antes, e assim por diante (contado em múltiplos de 24 horas).
    | O admin cancela a qualquer momento.
    |
    */

    'cancellation_deadline_days' => (int) env('RESERVATION_CANCELLATION_DEADLINE_DAYS', 0),

    /*
    |--------------------------------------------------------------------------
    | Conciliação de reservas
    |--------------------------------------------------------------------------
    |
    | De quantos em quantos minutos a rotina marca as reservas vencidas, apaga os itens delas e
    | recalcula os indicadores. É só limpeza e relatório: a disponibilidade dos assentos não depende
    | dela. Use um divisor de 60 (1, 2, 3, 4, 5, 6, 10, 12, 15, 20 ou 30).
    |
    */

    'reconcile_every_minutes' => (int) env('RESERVATIONS_RECONCILE_EVERY_MINUTES', 5),

];
