<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use Illuminate\Http\Request;

class MeController extends Controller
{
    /**
     * Meu perfil
     *
     * Devolve o usuário autenticado com sua role. O CPF vem sempre mascarado; `has_cpf` indica se já pode comprar.
     */
    public function show(Request $request): UserResource
    {
        return UserResource::make($request->user());
    }
}
