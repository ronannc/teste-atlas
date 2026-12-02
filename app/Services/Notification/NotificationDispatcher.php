<?php

namespace App\Services\Notification;

use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use Illuminate\Support\Carbon;

class NotificationDispatcher
{
    /**
     * Despacha o job de envio (com atraso, se for o caso) e registra o horário do despacho.
     *
     * Se a fila estiver fora, o despacho lança exceção e `dispatched_at` não é gravado: a varredura vai retomar.
     * Cada chamador decide se a exceção deve ou não derrubar o que ele estava fazendo.
     */
    public function dispatch(Notification $notification, int $delaySeconds = 0): void
    {
        $pending = SendNotificationJob::dispatch($notification->getKey());

        if ($delaySeconds > 0) {
            $pending->delay($delaySeconds);
        }

        // O despacho acontece quando o PendingDispatch é destruído; forçar aqui garante a exceção neste ponto.
        unset($pending);

        Notification::query()->whereKey($notification->getKey())->update(['dispatched_at' => Carbon::now()]);
    }
}
