<?php

use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
});

it('requires authentication on every event route', function () {
    $this->getJson('/api/v1/events')->assertUnauthorized();
    $this->postJson('/api/v1/events')->assertUnauthorized();
    $this->getJson("/api/v1/events/{$this->event->id}")->assertUnauthorized();
    $this->patchJson("/api/v1/events/{$this->event->id}")->assertUnauthorized();
    $this->deleteJson("/api/v1/events/{$this->event->id}")->assertUnauthorized();
});

it('lets a customer only read events', function () {
    actingWithToken($this->customer)->getJson('/api/v1/events')->assertOk();
    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}")->assertOk();
    actingWithToken($this->customer)->postJson('/api/v1/events', [])->assertForbidden();
    actingWithToken($this->customer)->patchJson("/api/v1/events/{$this->event->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($this->customer)->deleteJson("/api/v1/events/{$this->event->id}")->assertForbidden();
});

it('keeps an organizer away from another organizer event', function () {
    $other = User::factory()->organizer()->create();

    actingWithToken($other)->getJson("/api/v1/events/{$this->event->id}")->assertForbidden();
    actingWithToken($other)->patchJson("/api/v1/events/{$this->event->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($other)->deleteJson("/api/v1/events/{$this->event->id}")->assertForbidden();

    expect($this->event->fresh())->not->toBeNull();
});

it('answers 404 for an unknown event', function () {
    actingWithToken($this->organizer)->getJson('/api/v1/events/999999')->assertNotFound();
});
