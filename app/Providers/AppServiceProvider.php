<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Models\Reservation;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\OrganizerPolicy;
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

        // Cliente só enxerga as próprias reservas: a de outro responde 404 (não vaza que existe). O admin vê todas.
        Route::bind('reservation', fn (string $value): Reservation => Reservation::query()
            ->unless(
                request()->user()?->hasRole(RoleName::Admin) ?? true,
                fn ($query) => $query->where('user_id', request()->user()?->getKey()),
            )
            ->whereKey($value)
            ->firstOrFail());
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(strtolower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)
            ->by((string) $request->ip()));
    }
}
