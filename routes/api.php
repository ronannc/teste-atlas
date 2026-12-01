<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OrganizerController;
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

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [MeController::class, 'show'])->name('me');

        // A atualização é parcial, então só PATCH (o apiResource registraria também PUT).
        Route::apiResource('organizers', OrganizerController::class)->except('update');
        Route::patch('organizers/{organizer}', [OrganizerController::class, 'update'])->name('organizers.update');

        Route::apiResource('events', EventController::class)->except('update');
        Route::patch('events/{event}', [EventController::class, 'update'])->name('events.update');
        // Sem `store`: o cliente se autocadastra em POST /auth/register.
        Route::apiResource('customers', CustomerController::class)->except(['store', 'update']);
        Route::patch('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
    });
});
