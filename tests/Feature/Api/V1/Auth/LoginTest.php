<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->user = User::factory()->customer()->create([
        'email' => 'maria@example.com',
        'password' => 'senha-segura-1',
    ]);
});

it('logs in and returns a bearer token that opens /me', function () {
    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'maria@example.com',
        'password' => 'senha-segura-1',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'maria@example.com')
        ->assertJsonPath('data.user.role', 'customer');

    $this->withToken($response->json('data.token'))
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'maria@example.com');
});

it('returns the same error for an unknown email and a wrong password', function () {
    $unknown = $this->postJson('/api/v1/auth/login', [
        'email' => 'ninguem@example.com',
        'password' => 'qualquer-senha-1',
    ]);

    $wrongPassword = $this->postJson('/api/v1/auth/login', [
        'email' => 'maria@example.com',
        'password' => 'senha-errada-1',
    ]);

    $unknown->assertUnprocessable()->assertJsonValidationErrors('email');
    $wrongPassword->assertUnprocessable()->assertJsonValidationErrors('email');

    expect($unknown->json())->toEqual($wrongPassword->json());
});

it('requires email and password', function () {
    $this->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

it('limits login attempts per email and IP', function () {
    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'maria@example.com',
            'password' => 'senha-errada-1',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/login', [
        'email' => 'maria@example.com',
        'password' => 'senha-segura-1',
    ])->assertTooManyRequests();
});

it('expires the token after 24 hours', function () {
    $token = $this->postJson('/api/v1/auth/login', [
        'email' => 'maria@example.com',
        'password' => 'senha-segura-1',
    ])->json('data.token');

    $this->travel(25)->hours();

    $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
});
