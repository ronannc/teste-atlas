<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Services\Auth\LoginService;
use App\Services\Auth\LogoutService;
use App\Services\Auth\RegisterCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    /**
     * Cadastrar cliente
     *
     * Autocadastro público de cliente. O perfil é sempre `customer`: qualquer `role` enviada é ignorada.
     * Não devolve token, faça login em seguida. O CPF é opcional aqui, mas obrigatório na hora da compra.
     */
    public function register(RegisterRequest $request, RegisterCustomerService $service): JsonResponse
    {
        $user = $service->execute($request->validated());

        return UserResource::make($user)->response()->setStatusCode(201);
    }

    /**
     * Entrar
     *
     * Valida as credenciais e devolve um token Bearer (Sanctum) que expira em 24 horas.
     * Use o token no campo Authentication desta documentação para testar as rotas protegidas.
     * E-mail inexistente e senha errada devolvem a mesma resposta 422. Limite de 5 tentativas por minuto.
     *
     * @response array{data: array{token: string, token_type: 'Bearer', user: \App\Http\Resources\Api\V1\UserResource}}
     */
    public function login(LoginRequest $request, LoginService $service): JsonResponse
    {
        $result = $service->execute($request->validated('email'), $request->validated('password'));

        return response()->json([
            'data' => [
                'token' => $result['token'],
                'token_type' => 'Bearer',
                'user' => UserResource::make($result['user'])->resolve($request),
            ],
        ]);
    }

    /**
     * Sair
     *
     * Revoga apenas o token usado nesta requisição. Os demais tokens do usuário continuam válidos.
     */
    public function logout(Request $request, LogoutService $service): Response
    {
        $service->execute($request->user());

        return response()->noContent();
    }
}
