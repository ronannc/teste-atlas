<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->withCpf('529.982.247-25')->create();
});

it('lets the admin see any customer', function () {
    actingWithToken($this->admin)->getJson("/api/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $this->customer->id)
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.has_cpf', true)
        ->assertJsonMissingPath('data.cpf_hash');
});

it('lets a customer see only himself', function () {
    actingWithToken($this->customer)->getJson("/api/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->assertJsonPath('data.role', 'customer');
});
