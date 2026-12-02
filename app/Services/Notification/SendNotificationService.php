<?php

namespace App\Services\Notification;

use App\Models\Notification;
use App\Models\Ticket;
use App\Models\User;
use App\Services\User\AnonymizeUserService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendNotificationService
{
    /** Folga sobre o tempo limite da chamada para a reivindicação da notificação não vencer no meio dela. */
    private const CLAIM_MARGIN_SECONDS = 30;

    public function __construct(
        private readonly NotificationCircuitBreaker $breaker,
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    /**
     * Tenta enviar uma notificação ao provedor e grava o resultado.
     *
     * - 2xx: `sent`.
     * - Circuito aberto: não chama o provedor e se reagenda, sem gastar tentativa.
     * - Tempo limite, conexão, 5xx e 429: nova tentativa com espera crescente; esgotadas as tentativas, `failed`.
     *   Uma falha que abre (ou mantém aberto) o circuito é parte de uma queda do provedor, e não gasta tentativa:
     *   uma queda longa nunca joga notificações em `failed`.
     * - Outro 4xx (ex.: 422): erro permanente, `failed` na hora.
     *
     * Só uma execução por vez para a mesma notificação (reivindicação atômica), e nada aqui depende da compra.
     */
    public function execute(int $notificationId): void
    {
        if (! $this->claim($notificationId)) {
            return;
        }

        $notification = Notification::query()->findOrFail($notificationId);

        if ($reason = $this->reasonToSkip($notification)) {
            $this->finish($notification, Notification::SKIPPED, ['last_error' => $reason]);

            return;
        }

        $permit = $this->breaker->attempt();

        if ($permit === null) {
            $this->waitForCircuit($notification);

            return;
        }

        $this->call($notification, $permit);
    }

    /**
     * Reivindica a notificação com uma atualização atômica por chave primária: só quem a vence a envia.
     */
    private function claim(int $notificationId): bool
    {
        $now = Carbon::now();

        return Notification::query()
            ->whereKey($notificationId)
            ->where('status', Notification::PENDING)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', $now))
            ->update(['locked_until' => $now->copy()->addSeconds((int) config('notifications.timeout_seconds') + self::CLAIM_MARGIN_SECONDS)]) === 1;
    }

    private function call(Notification $notification, CircuitPermit $permit): void
    {
        try {
            $response = Http::acceptJson()
                ->timeout((int) config('notifications.timeout_seconds'))
                ->withHeaders(['Idempotency-Key' => $notification->uuid])
                ->post(rtrim((string) config('notifications.provider_url'), '/').'/api/notifications', $this->payload($notification));
        } catch (ConnectionException $e) {
            $this->failure($notification, $permit, str_contains($e->getMessage(), 'timed out') ? 'tempo limite' : 'falha de conexão');

            return;
        }

        $this->handleResponse($notification, $permit, $response);
    }

    private function handleResponse(Notification $notification, CircuitPermit $permit, Response $response): void
    {
        $status = $response->status();

        if ($response->successful()) {
            $this->breaker->recordSuccess($permit);
            // `last_error` e `last_error_at` ficam: são o histórico do último problema, mesmo depois do sucesso.
            $this->finish($notification, Notification::SENT, ['attempts' => $notification->attempts + 1]);
            Log::info('Notificação enviada', ['notification' => $notification->uuid, 'attempts' => $notification->attempts]);

            return;
        }

        if ($status >= 400 && $status < 500 && $status !== 429) {
            // O provedor respondeu: está de pé. Repetir um payload recusado não adianta.
            $this->breaker->recordSuccess($permit);
            $this->finish($notification, Notification::FAILED, [
                'attempts' => $notification->attempts + 1,
                'last_error' => "recusada pelo provedor (HTTP {$status})",
                'last_error_at' => Carbon::now(),
            ]);
            Log::warning('Notificação recusada pelo provedor', ['notification' => $notification->uuid, 'status' => $status]);

            return;
        }

        $retryAfter = $status === 503 && is_numeric($response->header('Retry-After')) ? (int) $response->header('Retry-After') : null;

        $this->failure($notification, $permit, $retryAfter !== null ? 'provedor fora do ar' : "HTTP {$status}", $retryAfter);
    }

    /**
     * Falha que repete: agenda a próxima tentativa ou, esgotadas, marca `failed`.
     */
    private function failure(Notification $notification, CircuitPermit $permit, string $error, ?int $retryAfter = null): void
    {
        $partOfOutage = $this->breaker->recordFailure($permit, $error, $retryAfter);

        // Uma queda do provedor não gasta tentativa: a notificação espera o circuito e tenta de novo.
        $attempts = $notification->attempts + ($partOfOutage ? 0 : 1);
        $record = [
            'attempts' => $attempts,
            'last_error' => $partOfOutage ? Notification::CIRCUIT_OPEN.": {$error}" : $error,
            'last_error_at' => Carbon::now(),
        ];

        if ($attempts >= (int) config('notifications.max_attempts')) {
            $this->finish($notification, Notification::FAILED, $record);
            Log::warning('Notificação esgotou as tentativas', ['notification' => $notification->uuid, 'attempts' => $attempts, 'error' => $error]);

            return;
        }

        $wait = $partOfOutage ? $this->breaker->secondsUntilRetry() : $this->backoff($attempts);

        $this->reschedule($notification, $wait, $record);
        Log::warning('Falha ao enviar notificação', ['notification' => $notification->uuid, 'attempts' => $attempts, 'error' => $error, 'circuit_open' => $partOfOutage]);
    }

    /** Circuito aberto: não chama o provedor e espera, sem gastar tentativa. */
    private function waitForCircuit(Notification $notification): void
    {
        // Cada espera renova `last_error_at` (o "batimento" da queda no Grafana), mantendo o motivo original.
        $reason = str_starts_with((string) $notification->last_error, Notification::CIRCUIT_OPEN)
            ? $notification->last_error
            : Notification::CIRCUIT_OPEN;

        // Um pouco de variação evita que milhares de jobs voltem no mesmo segundo quando o circuito reabre.
        $this->reschedule($notification, $this->breaker->secondsUntilRetry() + random_int(0, 3), [
            'last_error' => $reason,
            'last_error_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function reschedule(Notification $notification, int $seconds, array $changes): void
    {
        $notification->forceFill([...$changes, 'next_attempt_at' => Carbon::now()->addSeconds($seconds), 'locked_until' => null])->save();

        $this->dispatcher->dispatch($notification, $seconds);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function finish(Notification $notification, string $status, array $changes): void
    {
        $now = Carbon::now();

        $notification->forceFill([
            ...$changes,
            'status' => $status,
            'next_attempt_at' => null,
            'locked_until' => null,
            'sent_at' => $status === Notification::SENT ? $now : $notification->sent_at,
            'failed_at' => $status === Notification::FAILED ? $now : $notification->failed_at,
        ])->save();
    }

    /** Espera, em segundos, depois da falha de número `$attempts`. Passando do fim da lista, vale o último valor. */
    private function backoff(int $attempts): int
    {
        /** @var list<int> $steps */
        $steps = array_values((array) config('notifications.backoff_seconds'));

        return $steps === [] ? 60 : $steps[min($attempts, count($steps)) - 1];
    }

    private function reasonToSkip(Notification $notification): ?string
    {
        $user = User::withTrashed()->find($notification->user_id);

        if ($user === null || $user->trashed() || str_ends_with($user->email, '@'.AnonymizeUserService::EMAIL_DOMAIN)) {
            return 'destinatário removido';
        }

        if ($notification->reservation->cancelled_at !== null) {
            return 'compra cancelada antes do envio';
        }

        return null;
    }

    /**
     * Só o necessário: destinatário, tipo, dados do evento e os ingressos. Nunca o CPF nem o nome do comprador.
     *
     * @return array<string, mixed>
     */
    private function payload(Notification $notification): array
    {
        $reservation = $notification->reservation()->with('event')->firstOrFail();
        $user = User::withTrashed()->findOrFail($notification->user_id);

        return [
            'to' => $user->email,
            'type' => $notification->type,
            'data' => [
                'event_name' => $reservation->event->name,
                'venue' => $reservation->event->venue,
                'starts_at' => $reservation->event->starts_at->toIso8601String(),
                'tickets' => Ticket::query()
                    ->where('reservation_id', $reservation->getKey())
                    ->with('seat.sector')
                    ->orderBy('seat_id')
                    ->get()
                    ->map(fn (Ticket $ticket) => [
                        'code' => $ticket->code,
                        'label' => $ticket->seat->label(),
                        'sector_name' => $ticket->seat->sector->name,
                    ])
                    ->all(),
            ],
        ];
    }
}
