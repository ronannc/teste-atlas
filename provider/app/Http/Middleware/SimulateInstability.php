<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Faz o provedor se comportar mal de propósito (ver config/chaos.php):
 * atrasa a resposta, falha antes de enviar e pede a entrega duplicada.
 */
class SimulateInstability
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('chaos.enabled')) {
            return $next($request);
        }

        $this->wait();

        if ($this->happens(config('chaos.failure_rate'))) {
            return $this->failure();
        }

        $request->attributes->set('duplicate_delivery', $this->happens(config('chaos.duplicate_rate')));

        return $next($request);
    }

    private function wait(): void
    {
        $range = $this->happens(config('chaos.slow_rate')) ? 'chaos.slow_ms' : 'chaos.latency_ms';

        $milliseconds = random_int((int) config("{$range}.min"), (int) config("{$range}.max"));

        usleep($milliseconds * 1000);
    }

    private function failure(): JsonResponse
    {
        $status = random_int(0, 1) === 0 ? 500 : 503;

        return response()->json([
            'message' => 'O provedor de notificação falhou ao processar o envio.',
        ], $status);
    }

    private function happens(float $rate): bool
    {
        if ($rate <= 0) {
            return false;
        }

        return $rate >= 1 || mt_rand() / mt_getrandmax() < $rate;
    }
}
