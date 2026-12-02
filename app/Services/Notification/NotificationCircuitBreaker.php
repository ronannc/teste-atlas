<?php

namespace App\Services\Notification;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Circuit breaker da comunicação com o provedor de notificação. O estado vive no cache (Redis), então vale para
 * todos os workers.
 *
 * - `closed`: o provedor é chamado normalmente.
 * - `open`: ninguém chama o provedor até `reopens_at`.
 * - `half_open`: o tempo passou; uma ÚNICA chamada de prova (lock) decide se fecha ou reabre.
 *
 * O circuito abre com `threshold` falhas seguidas, ou na hora com um 503 que traga `Retry-After` (o modo "fora do
 * ar"). Um sucesso zera tudo.
 */
class NotificationCircuitBreaker
{
    private const FAILURES = 'notifications:breaker:failures';

    private const OPEN_UNTIL = 'notifications:breaker:open_until';

    private const OPENED_AT = 'notifications:breaker:opened_at';

    private const LAST_ERROR = 'notifications:breaker:last_error';

    private const LAST_SUCCESS = 'notifications:breaker:last_success_at';

    private const LAST_FAILURE = 'notifications:breaker:last_failure_at';

    private const PROBE_LOCK = 'notifications:breaker:probe';

    /** Quanto a chamada de prova pode segurar o lock (o tempo limite da chamada mais uma folga). */
    private const PROBE_LOCK_SECONDS = 30;

    /**
     * Pede licença para chamar o provedor. `null` quer dizer "não chame agora": use `secondsUntilRetry()`.
     */
    public function attempt(): ?CircuitPermit
    {
        $openUntil = $this->openUntil();

        if ($openUntil === null) {
            return new CircuitPermit(probe: false);
        }

        if (Carbon::now()->getTimestamp() < $openUntil) {
            return null;
        }

        // Meio aberto: só uma chamada de prova de cada vez.
        return Cache::lock(self::PROBE_LOCK, self::PROBE_LOCK_SECONDS)->get() ? new CircuitPermit(probe: true) : null;
    }

    /** Em quantos segundos vale tentar de novo (nunca menos que 1). */
    public function secondsUntilRetry(): int
    {
        $openUntil = $this->openUntil();

        if ($openUntil === null) {
            return 1;
        }

        $remaining = $openUntil - Carbon::now()->getTimestamp();

        // Meio aberto com a chamada de prova de outro worker em andamento: espera um pouco e confere de novo.
        return $remaining > 0 ? $remaining : 5;
    }

    public function recordSuccess(CircuitPermit $permit): void
    {
        Cache::forget(self::FAILURES);
        Cache::forget(self::OPEN_UNTIL);
        Cache::forget(self::OPENED_AT);
        Cache::put(self::LAST_SUCCESS, Carbon::now()->getTimestamp(), now()->addDay());

        $this->releaseProbe($permit);
    }

    /**
     * @param  string  $error  tipo do erro, sem dado pessoal
     * @param  int|null  $retryAfter  segundos do cabeçalho `Retry-After` de um 503 (modo "fora do ar")
     * @return bool `true` se esta falha abriu (ou reabriu) o circuito: é parte de uma queda do provedor, e não
     *              uma falha isolada
     */
    public function recordFailure(CircuitPermit $permit, string $error, ?int $retryAfter = null): bool
    {
        Cache::put(self::LAST_ERROR, $error, now()->addDay());
        Cache::put(self::LAST_FAILURE, Carbon::now()->getTimestamp(), now()->addDay());

        $failures = Cache::increment(self::FAILURES);
        Cache::put(self::FAILURES, (int) $failures, now()->addDay());

        $opened = true;

        if ($retryAfter !== null) {
            $this->open(max(1, min($retryAfter, (int) config('notifications.breaker.max_open_seconds'))));
        } elseif ($permit->probe || (int) $failures >= (int) config('notifications.breaker.threshold')) {
            $this->open((int) config('notifications.breaker.cooldown_seconds'));
        } else {
            $opened = false;
        }

        $this->releaseProbe($permit);

        return $opened;
    }

    /**
     * Estado para o painel do admin.
     *
     * @return array{state: string, opened_at: string|null, reopens_at: string|null, consecutive_failures: int, last_error: string|null, last_success_at: string|null, last_failure_at: string|null}
     */
    public function status(): array
    {
        $openUntil = $this->openUntil();
        $now = Carbon::now()->getTimestamp();

        return [
            'state' => $openUntil === null ? 'closed' : ($now < $openUntil ? 'open' : 'half_open'),
            'opened_at' => $this->iso(Cache::get(self::OPENED_AT)),
            'reopens_at' => $this->iso($openUntil),
            'consecutive_failures' => (int) Cache::get(self::FAILURES, 0),
            'last_error' => Cache::get(self::LAST_ERROR),
            'last_success_at' => $this->iso(Cache::get(self::LAST_SUCCESS)),
            'last_failure_at' => $this->iso(Cache::get(self::LAST_FAILURE)),
        ];
    }

    private function open(int $seconds): void
    {
        $now = Carbon::now()->getTimestamp();

        Cache::put(self::OPEN_UNTIL, $now + $seconds, now()->addSeconds($seconds + 3600));
        Cache::put(self::OPENED_AT, $now, now()->addSeconds($seconds + 3600));
    }

    private function releaseProbe(CircuitPermit $permit): void
    {
        if ($permit->probe) {
            Cache::lock(self::PROBE_LOCK)->forceRelease();
        }
    }

    private function openUntil(): ?int
    {
        $value = Cache::get(self::OPEN_UNTIL);

        return $value === null ? null : (int) $value;
    }

    private function iso(mixed $timestamp): ?string
    {
        return $timestamp === null ? null : Carbon::createFromTimestampUTC((int) $timestamp)->toIso8601String();
    }
}
