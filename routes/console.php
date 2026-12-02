<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Conciliação das reservas: limpeza e indicadores. Só uma execução por vez, mesmo com mais de um scheduler.
// A disponibilidade dos assentos NÃO depende dela. Use um divisor de 60 em `reservations.reconcile_every_minutes`.
$reconcileEvery = max(1, min(60, (int) config('reservations.reconcile_every_minutes')));
Schedule::command('reservations:reconcile')
    ->cron("*/{$reconcileEvery} * * * *")
    ->withoutOverlapping(10)
    ->onOneServer();

// Retenção (LGPD): apaga os ingressos de eventos passados, uma vez por dia.
Schedule::command('tickets:purge-past-events')->dailyAt('03:00')->withoutOverlapping()->onOneServer();

// Varredura das notificações: redespacha o envio de quem ficou pendente e atrasado (despacho perdido). Uma por vez.
Schedule::command('notifications:dispatch-pending')->everyMinute()->withoutOverlapping(5)->onOneServer();
