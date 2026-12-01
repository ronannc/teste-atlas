<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->user = User::factory()->customer()->create();
});

it('revokes only the token used in the request', function () {
    $tokenToRevoke = $this->user->createToken('a')->plainTextToken;
    $otherToken = $this->user->createToken('b')->plainTextToken;

    $this->withToken($tokenToRevoke)->postJson('/api/v1/auth/logout')->assertNoContent();

    // O guard guarda o usuário resolvido; limpa entre requisições para testar o token de verdade.
    app('auth')->forgetGuards();
    $this->withToken($tokenToRevoke)->getJson('/api/v1/me')->assertUnauthorized();

    app('auth')->forgetGuards();
    $this->withToken($otherToken)->getJson('/api/v1/me')->assertOk();
});

it('rejects logout without a token', function () {
    $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
});
