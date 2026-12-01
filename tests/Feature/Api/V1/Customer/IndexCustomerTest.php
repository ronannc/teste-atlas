<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
});

it('lists only customers, with the CPF masked', function () {
    User::factory()->customer()->withCpf('529.982.247-25')->create();
    User::factory()->organizer()->count(2)->create();

    $response = actingWithToken($this->admin)->getJson('/api/v1/customers')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.role'))->toBe('customer')
        ->and($response->json('data.0.cpf'))->toBe('***.982.247-**');

    $response->assertJsonMissingPath('data.0.cpf_hash');
});

it('paginates with 15 per page by default, accepts per_page and caps it at 100', function () {
    User::factory()->customer()->count(20)->create();

    actingWithToken($this->admin)->getJson('/api/v1/customers')->assertOk()->assertJsonCount(15, 'data');
    actingWithToken($this->admin)->getJson('/api/v1/customers?per_page=7')->assertOk()->assertJsonCount(7, 'data');
    actingWithToken($this->admin)->getJson('/api/v1/customers?per_page=101')
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('filters by has_cpf', function () {
    User::factory()->customer()->withCpf('529.982.247-25')->create(['name' => 'Com CPF']);
    User::factory()->customer()->create(['name' => 'Sem CPF']);

    $with = actingWithToken($this->admin)->getJson('/api/v1/customers?has_cpf=1')->json('data.*.name');
    $without = actingWithToken($this->admin)->getJson('/api/v1/customers?has_cpf=0')->json('data.*.name');
    $all = actingWithToken($this->admin)->getJson('/api/v1/customers')->json('data.*.name');

    expect($with)->toBe(['Com CPF'])
        ->and($without)->toBe(['Sem CPF'])
        ->and($all)->toHaveCount(2);
});

it('searches by name or email and sorts', function () {
    User::factory()->customer()->create(['name' => 'Carla', 'email' => 'carla@mail.test']);
    User::factory()->customer()->create(['name' => 'Ana', 'email' => 'ana@mail.test']);

    $search = actingWithToken($this->admin)->getJson('/api/v1/customers?search=carla')->json('data.*.name');
    $sorted = actingWithToken($this->admin)->getJson('/api/v1/customers?sort=name&direction=asc')->json('data.*.name');

    expect($search)->toBe(['Carla'])->and($sorted)->toBe(['Ana', 'Carla']);
});

it('rejects invalid listing parameters', function (string $query, string $field) {
    actingWithToken($this->admin)->getJson("/api/v1/customers?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    ['sort=password', 'sort'],
    ['direction=sideways', 'direction'],
    ['has_cpf=talvez', 'has_cpf'],
]);
