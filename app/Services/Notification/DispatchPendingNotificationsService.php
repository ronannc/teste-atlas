<?php

namespace App\Services\Notification;

use App\Models\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchPendingNotificationsService
{
    private const CHUNK = 200;

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /**
     * Varredura: redespacha o job de quem continua `pending` e ATRASADO mais que `notifications.sweep_grace_seconds`.
     * É a rede de segurança para um despacho perdido (fila fora do ar na confirmação, Redis reiniciado, worker que
     * morreu no meio do envio).
     *
     * Ficam de fora: o que ainda não venceu, o que está reivindicado por um job em andamento e o que foi despachado
     * há pouco (uma fila só atrasada não é inundada de duplicatas). Um job duplicado seria inofensivo, porque só um
     * ganha a reivindicação, mas custaria fila à toa.
     *
     * Se a fila estiver fora, para sem erro: a próxima varredura tenta de novo.
     *
     * @return int quantas notificações foram redespachadas
     */
    public function execute(): int
    {
        $now = Carbon::now();
        $limit = $now->copy()->subSeconds((int) config('notifications.sweep_grace_seconds'));
        $dispatched = 0;

        Notification::query()
            ->where('status', Notification::PENDING)
            ->where('next_attempt_at', '<=', $limit)
            ->where(fn ($query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', $now))
            ->where(fn ($query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', $limit))
            ->chunkById(self::CHUNK, function ($notifications) use (&$dispatched): bool {
                foreach ($notifications as $notification) {
                    try {
                        $this->dispatcher->dispatch($notification);
                    } catch (Throwable $e) {
                        Log::warning('Varredura de notificações interrompida: não foi possível despachar', ['exception' => $e::class]);

                        return false;
                    }

                    $dispatched++;
                }

                return true;
            });

        return $dispatched;
    }
}
