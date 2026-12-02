<?php

namespace App\Http\Middleware;

use App\Enums\RoleName;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Autentica o webhook de pagamento (simulado), que não tem cliente logado.
 *
 * Aceita, no cabeçalho `Authorization: Bearer ...`:
 * 1. o token do webhook (`services.payments.webhook_token`, do `.env`), comparado com `hash_equals`; ou
 * 2. o token de login de um **admin**, para confirmar manualmente (o admin pode tudo).
 *
 * Um token do webhook vazio ou não configurado nunca autentica. Usuário logado que não é admin recebe 403.
 * Roda ANTES do route model binding (ver `bootstrap/app.php`), para quem não está autenticado não descobrir,
 * por 404, quais reservas existem.
 */
class AuthenticatePaymentWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            throw new AuthenticationException;
        }

        $expected = (string) config('services.payments.webhook_token');

        if ($expected !== '' && hash_equals($expected, $token)) {
            return $next($request);
        }

        $user = Auth::guard('sanctum')->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        if (! $user->hasRole(RoleName::Admin)) {
            throw new AccessDeniedHttpException;
        }

        return $next($request);
    }
}
