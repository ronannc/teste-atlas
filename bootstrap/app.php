<?php

use App\Exceptions\ApiErrorResponses;
use App\Http\Middleware\AuthenticatePaymentWebhook;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A autenticação do webhook vem antes do route model binding: sem token, 401 (e não 404 da reserva).
        // API pura: quem não está autenticado recebe 401, nunca um redirecionamento para uma tela de login
        // (que não existe). Vale também para um GET sem `Accept: application/json`, como o de uma tag <img>.
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: AuthenticatePaymentWebhook::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiErrorResponses::register($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
