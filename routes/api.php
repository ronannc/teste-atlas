<?php

use Illuminate\Support\Facades\Route;

// Prefixo final: /api/v1. As rotas entram por escopo (eventos, clientes, organizadores...).
Route::prefix('v1')->name('v1.')->group(function () {
    //
});
