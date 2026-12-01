<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
});

it('requires authentication on every organizer route', function () {
    $this->getJson('/api/v1/organizers')->assertUnauthorized();
    $this->postJson('/api/v1/organizers')->assertUnauthorized();
    $this->getJson("/api/v1/organizers/{$this->organizer->id}")->assertUnauthorized();
    $this->patchJson("/api/v1/organizers/{$this->organizer->id}")->assertUnauthorized();
    $this->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertUnauthorized();
});

it('lets only the admin list, create and delete organizers', function (string $role) {
    $actor = User::factory()->{$role}()->create();

    actingWithToken($actor)->getJson('/api/v1/organizers')->assertForbidden();
    actingWithToken($actor)->postJson('/api/v1/organizers', [])->assertForbidden();
    actingWithToken($actor)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertForbidden();
})->with(['organizer', 'customer']);

it('authorizes before validating (403 wins over 422)', function () {
    actingWithToken($this->customer)
        ->postJson('/api/v1/organizers', ['email' => 'invalido'])
        ->assertForbidden();
});

it('does not let an organizer delete himself', function () {
    actingWithToken($this->organizer)
        ->deleteJson("/api/v1/organizers/{$this->organizer->id}")
        ->assertForbidden();

    expect($this->organizer->fresh())->not->toBeNull();
});
