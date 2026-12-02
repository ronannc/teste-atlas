<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\OrganizerPolicy;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerSuperAdmin();
        $this->registerPolicies();
        $this->registerRouteBindings();
        $this->registerRateLimiters();
        $this->registerApiDocs();
    }

    /**
     * O admin é o perfil master: passa por qualquer verificação de permissão.
     * Retornar null para os demais deixa as Policies e permissions decidirem.
     */
    private function registerSuperAdmin(): void
    {
        Gate::before(fn (User $user): ?bool => $user->hasRole(RoleName::Admin) ? true : null);
    }

    /**
     * Organizadores e clientes são o mesmo model (User), então uma Policy por model não serve.
     * Cada Policy é ligada a Gates nomeados `<contexto>.<ação>` (os mesmos nomes das permissions).
     */
    private function registerPolicies(): void
    {
        $abilities = [
            'view-any' => 'viewAny',
            'view' => 'view',
            'create' => 'create',
            'update' => 'update',
            'delete' => 'delete',
        ];

        foreach ($abilities as $ability => $method) {
            Gate::define("organizers.{$ability}", [OrganizerPolicy::class, $method]);
            Gate::define("customers.{$ability}", [CustomerPolicy::class, $method]);
        }
    }

    /**
     * `{organizer}` e `{customer}` só resolvem usuários com a role certa (e não removidos):
     * qualquer outro id responde 404, como se não existisse.
     */
    private function registerRouteBindings(): void
    {
        Route::bind('organizer', fn (string $value): User => User::query()
            ->role(RoleName::Organizer->value)
            ->whereKey($value)
            ->firstOrFail());

        Route::bind('customer', fn (string $value): User => User::query()
            ->role(RoleName::Customer->value)
            ->whereKey($value)
            ->firstOrFail());

        // Cliente só enxerga as próprias reservas e ingressos: o de outro responde 404 (não vaza que existe).
        // O admin vê todos. Sem usuário resolvido (webhook, já autenticado pelo token), não restringe.
        $ownedOrAll = fn (string $model) => fn (string $value) => $model::query()
            ->unless(
                request()->user()?->hasRole(RoleName::Admin) ?? true,
                fn ($query) => $query->where('user_id', request()->user()?->getKey()),
            )
            ->whereKey($value)
            ->firstOrFail();

        Route::bind('reservation', $ownedOrAll(Reservation::class));
        Route::bind('ticket', $ownedOrAll(Ticket::class));
    }

    /**
     * O webhook de pagamento não usa o login (Sanctum): documenta o esquema próprio dele (`webhookToken`), em
     * vez de aparecer como rota aberta. O Scramble é dependência de desenvolvimento, então o código se protege.
     */
    private function registerApiDocs(): void
    {
        if (! class_exists(Scramble::class)) {
            return;
        }

        Scramble::configure()
            ->withDocumentTransformers(fn (OpenApi $openApi) => $openApi->components->addSecurityScheme(
                'webhookToken',
                SecurityScheme::http('bearer'),
            ))
            ->withOperationTransformers(function (Operation $operation, RouteInfo $routeInfo): void {
                if (str_starts_with((string) $routeInfo->route->getName(), 'v1.webhooks.')) {
                    $operation->security = [new SecurityRequirement(['webhookToken' => []])];
                }
            });
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(strtolower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)
            ->by((string) $request->ip()));
    }
}
