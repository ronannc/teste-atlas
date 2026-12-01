<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(fn () => $this->seed(RolePermissionSeeder::class));

it('returns the authenticated user with role and masked CPF', function () {
    $user = User::factory()->customer()->withCpf('529.982.247-25')->create();

    $this->withToken($user->createToken('t')->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.role', 'customer')
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.has_cpf', true)
        ->assertJsonMissingPath('data.cpf_hash')
        ->assertJsonMissingPath('data.password');
});

it('returns a null CPF when the user has none', function () {
    $user = User::factory()->organizer()->create();

    $this->withToken($user->createToken('t')->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.role', 'organizer')
        ->assertJsonPath('data.cpf', null)
        ->assertJsonPath('data.has_cpf', false);
});

it('rejects requests without a valid token', function () {
    $this->getJson('/api/v1/me')->assertUnauthorized();
    $this->withToken('token-invalido')->getJson('/api/v1/me')->assertUnauthorized();
});
