<?php

use App\Enums\RoleName;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
});

function organizerPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ana Organizadora',
        'email' => 'ana@show.test',
        'password' => 'senha-inicial-1',
        'password_confirmation' => 'senha-inicial-1',
    ], $overrides);
}

it('lets the admin create an organizer', function () {
    $response = actingWithToken($this->admin)->postJson('/api/v1/organizers', organizerPayload(['email' => 'ANA@Show.test']));

    $response->assertCreated()
        ->assertJsonPath('data.email', 'ana@show.test')
        ->assertJsonPath('data.role', 'organizer')
        ->assertJsonPath('data.has_cpf', false)
        ->assertJsonMissingPath('data.password');

    $organizer = User::firstWhere('email', 'ana@show.test');

    expect($organizer->hasRole(RoleName::Organizer))->toBeTrue()
        ->and(Hash::check('senha-inicial-1', $organizer->password))->toBeTrue();
});

it('ignores a role sent in the body', function () {
    actingWithToken($this->admin)
        ->postJson('/api/v1/organizers', organizerPayload(['role' => 'admin']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'organizer');

    expect(User::firstWhere('email', 'ana@show.test')->hasRole(RoleName::Admin))->toBeFalse();
});

it('rejects invalid data', function (array $overrides, string $field) {
    actingWithToken($this->admin)
        ->postJson('/api/v1/organizers', organizerPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'invalid email' => [['email' => 'nao-e-email'], 'email'],
    'missing password' => [['password' => '', 'password_confirmation' => ''], 'password'],
    'short password' => [['password' => 'curta', 'password_confirmation' => 'curta'], 'password'],
    'password confirmation mismatch' => [['password_confirmation' => 'outra-coisa-1'], 'password'],
    'missing password confirmation' => [['password_confirmation' => ''], 'password'],
]);

it('rejects a duplicated email', function () {
    User::factory()->create(['email' => 'ana@show.test']);

    actingWithToken($this->admin)
        ->postJson('/api/v1/organizers', organizerPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});
