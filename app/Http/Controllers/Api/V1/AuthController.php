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
    public function register(RegisterRequest $request, RegisterCustomerService $service): JsonResponse
    {
        $user = $service->execute($request->validated());

        return UserResource::make($user)->response()->setStatusCode(201);
    }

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

    public function logout(Request $request, LogoutService $service): Response
    {
        $service->execute($request->user());

        return response()->noContent();
    }
}
