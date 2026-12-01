<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
});

it('lets the admin see any organizer', function () {
    actingWithToken($this->admin)->getJson("/api/v1/organizers/{$this->organizer->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $this->organizer->id)
        ->assertJsonPath('data.role', 'organizer');
});

it('lets an organizer see only himself', function () {
    $other = User::factory()->organizer()->create();

    actingWithToken($this->organizer)->getJson("/api/v1/organizers/{$this->organizer->id}")->assertOk();
    actingWithToken($this->organizer)->getJson("/api/v1/organizers/{$other->id}")->assertForbidden();
});

it('denies a customer', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($customer)->getJson("/api/v1/organizers/{$this->organizer->id}")->assertForbidden();
});

it('answers 404 for ids that are not organizers', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($this->admin)->getJson("/api/v1/organizers/{$customer->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson("/api/v1/organizers/{$this->admin->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson('/api/v1/organizers/999999')->assertNotFound();
});
