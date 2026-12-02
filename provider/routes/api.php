<?php

use App\Http\Controllers\NotificationController;
use App\Http\Middleware\SimulateInstability;
use Illuminate\Support\Facades\Route;

Route::post('notifications', [NotificationController::class, 'store'])
    ->middleware(SimulateInstability::class);
