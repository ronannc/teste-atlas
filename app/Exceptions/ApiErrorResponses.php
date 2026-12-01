<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Respostas de erro da API (rotas `api/*`) em português e sem vazar detalhes internos:
 * nem o nome da classe do model (`App\Models\User`), nem a pilha de execução.
 *
 * Todas seguem o formato `{ "message": "..." }`. A validação (422) mantém o formato padrão do Laravel,
 * `{ "message": "...", "errors": { ... } }`, já traduzido em `lang/pt_BR`.
 */
class ApiErrorResponses
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(fn (AuthenticationException $e, Request $request) => self::respond($request, 401, 'Não autenticado.'));

        // O Laravel converte `AuthorizationException` (Policy/Gate) em `AccessDeniedHttpException`
        // e `ModelNotFoundException` (route model binding) em `NotFoundHttpException` ANTES de
        // chamar estes renderizadores, então é nas exceções HTTP que a resposta é trocada.
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) => self::respond($request, 403, 'Você não tem permissão para realizar esta ação.'));

        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => self::respond(
            $request,
            404,
            $e->getPrevious() instanceof ModelNotFoundException ? 'Recurso não encontrado.' : 'Rota não encontrada.',
        ));

        $exceptions->render(fn (MethodNotAllowedHttpException $e, Request $request) => self::respond($request, 405, 'Método não permitido para esta rota.', $e));

        $exceptions->render(fn (TooManyRequestsHttpException $e, Request $request) => self::respond($request, 429, 'Muitas tentativas. Tente novamente em instantes.', $e));
    }

    /**
     * Devolve `null` fora da API, para o Laravel seguir com o tratamento padrão.
     */
    private static function respond(Request $request, int $status, string $message, ?HttpExceptionInterface $source = null): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        // Mantém cabeçalhos úteis: `Allow` no 405 e `Retry-After`/`X-RateLimit-*` no 429.
        return response()->json(['message' => $message], $status, $source?->getHeaders() ?? []);
    }
}
