<?php

use App\Enums\RoleName;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->seed(RolePermissionSeeder::class));

function registerPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Maria Cliente',
        'email' => 'maria@example.com',
        'password' => 'senha-segura-1',
        'password_confirmation' => 'senha-segura-1',
    ], $overrides);
}

it('registers a customer without issuing a token', function () {
    $response = $this->postJson('/api/v1/auth/register', registerPayload());

    $response->assertCreated()
        ->assertJsonPath('data.email', 'maria@example.com')
        ->assertJsonPath('data.role', 'customer')
        ->assertJsonPath('data.has_cpf', false)
        ->assertJsonPath('data.cpf', null)
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.password');

    expect(User::firstWhere('email', 'maria@example.com')->hasRole(RoleName::Customer))->toBeTrue();
});

it('ignores a role sent in the body', function () {
    $this->postJson('/api/v1/auth/register', registerPayload(['role' => 'admin']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'customer');

    expect(User::firstWhere('email', 'maria@example.com')->hasRole(RoleName::Admin))->toBeFalse();
});

it('stores the email in lowercase', function () {
    $this->postJson('/api/v1/auth/register', registerPayload(['email' => 'MARIA@Example.com']))
        ->assertCreated()
        ->assertJsonPath('data.email', 'maria@example.com');
});

it('protects the CPF: encrypted at rest, hashed and masked in the response', function () {
    $response = $this->postJson('/api/v1/auth/register', registerPayload(['cpf' => '529.982.247-25']));

    $response->assertCreated()
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.has_cpf', true)
        ->assertJsonMissingPath('data.cpf_hash');

    $row = DB::table('users')->where('email', 'maria@example.com')->first();

    expect($row->cpf)->not->toContain('52998224725')
        ->and($row->cpf_hash)->toHaveLength(64)
        ->and(User::firstWhere('email', 'maria@example.com')->cpf)->toBe('52998224725');
});

it('rejects invalid registration data', function (array $overrides, string $field) {
    $this->postJson('/api/v1/auth/register', registerPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'invalid email' => [['email' => 'nao-e-email'], 'email'],
    'short password' => [['password' => 'curta', 'password_confirmation' => 'curta'], 'password'],
    'password confirmation mismatch' => [['password_confirmation' => 'outra-coisa-1'], 'password'],
    'invalid CPF' => [['cpf' => '111.111.111-11'], 'cpf'],
    'CPF with wrong check digit' => [['cpf' => '529.982.247-26'], 'cpf'],
]);

it('rejects a duplicated email', function () {
    User::factory()->create(['email' => 'maria@example.com']);

    $this->postJson('/api/v1/auth/register', registerPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('rejects a CPF already used by another account, in any format', function () {
    User::factory()->withCpf('529.982.247-25')->create();

    $this->postJson('/api/v1/auth/register', registerPayload(['cpf' => '52998224725']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cpf');
});

it('limits registration attempts per IP', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/v1/auth/register', registerPayload(['email' => 'invalido']))
            ->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/register', registerPayload(['email' => 'invalido']))
        ->assertTooManyRequests();
});
