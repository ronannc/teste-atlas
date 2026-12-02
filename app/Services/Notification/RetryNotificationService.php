<?php

namespace App\Services\Notification;

use App\Exceptions\BusinessRuleException;
use App\Models\Notification;
use Illuminate\Support\Carbon;

class RetryNotificationService
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /**
     * Reenvia uma notificação `failed`: volta para `pending` com as tentativas zeradas e despacha o job.
     * A atualização é atômica e só vale para `failed`, então dois reenvios ao mesmo tempo não se atropelam.
     *
     * @throws BusinessRuleException a notificação não está `failed`
     */
    public function execute(Notification $notification): Notification
    {
        $reset = Notification::query()
            ->whereKey($notification->getKey())
            ->where('status', Notification::FAILED)
            ->update([
                'status' => Notification::PENDING,
                'attempts' => 0,
                'next_attempt_at' => Carbon::now(),
                'locked_until' => null,
                'dispatched_at' => null,
                'failed_at' => null,
                'last_error' => null,
                'last_error_at' => null,
                'updated_at' => Carbon::now(),
            ]);

        if ($reset !== 1) {
            throw new BusinessRuleException('Só uma notificação com falha pode ser reenviada.');
        }

        $notification->refresh();

        // Se a fila estiver fora, a notificação já está `pending` e a varredura a despacha depois.
        try {
            $this->dispatcher->dispatch($notification);
        } catch (\Throwable) {
            // mantido pendente de propósito
        }

        return $notification->refresh();
    }
}
