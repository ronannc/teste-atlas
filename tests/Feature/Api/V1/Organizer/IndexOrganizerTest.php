<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
});

it('lists only organizers', function () {
    User::factory()->organizer()->count(3)->create();
    User::factory()->customer()->count(2)->create();

    $response = actingWithToken($this->admin)->getJson('/api/v1/organizers')->assertOk();

    expect($response->json('data'))->toHaveCount(3)
        ->and(collect($response->json('data'))->pluck('role')->unique()->all())->toBe(['organizer']);
});

it('paginates with 15 per page by default and accepts per_page', function () {
    User::factory()->organizer()->count(20)->create();

    actingWithToken($this->admin)->getJson('/api/v1/organizers')
        ->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 20);

    actingWithToken($this->admin)->getJson('/api/v1/organizers?per_page=5&page=2')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.current_page', 2);
});

it('rejects an invalid per_page, with a cap of 100', function (string $query) {
    actingWithToken($this->admin)->getJson("/api/v1/organizers?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
})->with(['per_page=101', 'per_page=0', 'per_page=abc']);

it('accepts the maximum per_page of 100', function () {
    actingWithToken($this->admin)->getJson('/api/v1/organizers?per_page=100')->assertOk();
});

it('searches by name or email, escaping LIKE wildcards', function () {
    User::factory()->organizer()->create(['name' => 'Ana Souza', 'email' => 'ana@show.test']);
    User::factory()->organizer()->create(['name' => 'Bruno Lima', 'email' => 'bruno@teatro.test']);

    $byName = actingWithToken($this->admin)->getJson('/api/v1/organizers?search=souza')->json('data');
    $byEmail = actingWithToken($this->admin)->getJson('/api/v1/organizers?search=teatro')->json('data');
    $wildcard = actingWithToken($this->admin)->getJson('/api/v1/organizers?search=%25')->json('data');

    expect($byName)->toHaveCount(1)->and($byName[0]['name'])->toBe('Ana Souza')
        ->and($byEmail)->toHaveCount(1)->and($byEmail[0]['name'])->toBe('Bruno Lima')
        ->and($wildcard)->toBeEmpty();
});

it('sorts by an allowed column and direction', function () {
    User::factory()->organizer()->create(['name' => 'Carla']);
    User::factory()->organizer()->create(['name' => 'Ana']);
    User::factory()->organizer()->create(['name' => 'Bia']);

    $asc = actingWithToken($this->admin)->getJson('/api/v1/organizers?sort=name&direction=asc')->json('data.*.name');
    $desc = actingWithToken($this->admin)->getJson('/api/v1/organizers?sort=name&direction=desc')->json('data.*.name');

    expect($asc)->toBe(['Ana', 'Bia', 'Carla'])
        ->and($desc)->toBe(['Carla', 'Bia', 'Ana']);
});

it('rejects a sort column outside the allowed list', function () {
    actingWithToken($this->admin)->getJson('/api/v1/organizers?sort=password')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort');
});

it('does not expose sensitive fields in the list', function () {
    User::factory()->organizer()->create();

    actingWithToken($this->admin)->getJson('/api/v1/organizers')
        ->assertOk()
        ->assertJsonMissingPath('data.0.password')
        ->assertJsonMissingPath('data.0.cpf_hash');
});
