<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->create();
});

it('requires authentication on every customer route', function () {
    $this->getJson('/api/v1/customers')->assertUnauthorized();
    $this->getJson("/api/v1/customers/{$this->customer->id}")->assertUnauthorized();
    $this->patchJson("/api/v1/customers/{$this->customer->id}")->assertUnauthorized();
    $this->deleteJson("/api/v1/customers/{$this->customer->id}")->assertUnauthorized();
});

it('has no route to create a customer (self registration only)', function () {
    actingWithToken($this->admin)->postJson('/api/v1/customers', ['name' => 'X'])->assertStatus(405);
});

it('denies organizers on every customer route', function () {
    $organizer = User::factory()->organizer()->create();

    actingWithToken($organizer)->getJson('/api/v1/customers')->assertForbidden();
    actingWithToken($organizer)->getJson("/api/v1/customers/{$this->customer->id}")->assertForbidden();
    actingWithToken($organizer)->patchJson("/api/v1/customers/{$this->customer->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($organizer)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertForbidden();
});

it('denies a customer from listing, and from reaching another customer', function () {
    $other = User::factory()->customer()->create();

    actingWithToken($this->customer)->getJson('/api/v1/customers')->assertForbidden();
    actingWithToken($this->customer)->getJson("/api/v1/customers/{$other->id}")->assertForbidden();
    actingWithToken($this->customer)->patchJson("/api/v1/customers/{$other->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($this->customer)->deleteJson("/api/v1/customers/{$other->id}")->assertForbidden();

    expect($other->fresh())->not->toBeNull();
});

it('answers 404 for ids that are not customers', function () {
    $organizer = User::factory()->organizer()->create();

    actingWithToken($this->admin)->getJson("/api/v1/customers/{$organizer->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson("/api/v1/customers/{$this->admin->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson('/api/v1/customers/999999')->assertNotFound();
});
