<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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

    private function registerRateLimiters(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(strtolower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)
            ->by((string) $request->ip()));
    }
}
