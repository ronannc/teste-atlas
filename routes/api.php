<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrganizerController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Http\Controllers\Api\V1\SeatController;
use App\Http\Controllers\Api\V1\SectorController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Middleware\AuthenticatePaymentWebhook;
use Illuminate\Support\Facades\Route;

// Prefixo final: /api/v1. As rotas entram por escopo (eventos, clientes, organizadores...).
Route::prefix('v1')->name('v1.')->group(function () {
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:register')->name('register');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:login')->name('login');
        Route::post('logout', [AuthController::class, 'logout'])
            ->middleware('auth:sanctum')->name('logout');
    });

    // Webhook de pagamento (simulado): sem cliente logado, com token próprio (ou o login de um admin).
    Route::post('webhooks/reservations/{reservation}/confirm', [PaymentWebhookController::class, 'confirm'])
        ->middleware(AuthenticatePaymentWebhook::class)->name('webhooks.reservations.confirm');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [MeController::class, 'show'])->name('me');

        // A atualização é parcial, então só PATCH (o apiResource registraria também PUT).
        Route::apiResource('organizers', OrganizerController::class)->except('update');
        Route::patch('organizers/{organizer}', [OrganizerController::class, 'update'])->name('organizers.update');

        Route::apiResource('events', EventController::class)->except('update');
        Route::patch('events/{event}', [EventController::class, 'update'])->name('events.update');

        // Setores aninhados no evento: `scoped()` garante que o setor pertence ao evento (senão, 404).
        Route::apiResource('events.sectors', SectorController::class)->except('update')->scoped();
        Route::patch('events/{event}/sectors/{sector}', [SectorController::class, 'update'])
            ->scopeBindings()->name('events.sectors.update');

        Route::get('events/{event}/stats', [EventController::class, 'stats'])->name('events.stats');
        Route::get('events/{event}/sales-report', [EventController::class, 'salesReport'])->name('events.sales-report');
        Route::get('events/{event}/seats', [SeatController::class, 'index'])->name('events.seats.index');

        Route::post('events/{event}/reservations', [ReservationController::class, 'store'])->name('events.reservations.store');
        Route::get('reservations', [ReservationController::class, 'index'])->name('reservations.index');
        Route::get('reservations/{reservation}', [ReservationController::class, 'show'])->name('reservations.show');
        Route::post('reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->name('reservations.cancel');

        Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
        Route::get('tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
        Route::get('tickets/{ticket}/qr', [TicketController::class, 'qr'])->name('tickets.qr');

        // Sem `store`: o cliente se autocadastra em POST /auth/register.
        Route::apiResource('customers', CustomerController::class)->except(['store', 'update']);
        Route::patch('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::get('customers/{customer}/stats', [CustomerController::class, 'stats'])->name('customers.stats');
    });
});
