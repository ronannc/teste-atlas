<?php

namespace App\Jobs;

use App\Services\Notification\SendNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envia UMA notificação ao comprador pelo provedor. Roda em um worker, fora da API e fora da transação da
 * confirmação.
 *
 * Os erros do provedor NÃO viram exceção: o resultado (enviada, nova tentativa, falha) é gravado na tabela
 * `notifications`, que é o que fica visível. Por isso `tries = 1`: uma exceção aqui é um erro inesperado do nosso
 * código, e repetir o job não o corrige. A notificação continua `pending` e a varredura a retoma.
 */
class SendNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $notificationId)
    {
        $this->onQueue((string) config('notifications.queue'));
    }

    public function handle(SendNotificationService $service): void
    {
        $service->execute($this->notificationId);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Erro inesperado no envio de notificação', [
            'notification_id' => $this->notificationId,
            'exception' => $exception::class,
        ]);
    }
}
