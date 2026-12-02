<?php

use App\Models\CustomerStats;
use App\Models\Event;
use App\Models\EventStats;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->otherOrganizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
});

it('shows the event indicators to the owner organizer and to the admin', function () {
    EventStats::query()->forceCreate([
        'event_id' => $this->event->id, 'reservations_count' => 10, 'confirmed_count' => 6,
        'cancelled_count' => 1, 'expired_count' => 3, 'updated_at' => now(),
    ]);

    actingWithToken($this->organizer)->getJson("/api/v1/events/{$this->event->id}/stats")
        ->assertOk()
        ->assertJsonPath('data.reservations', 10)
        ->assertJsonPath('data.confirmed', 6)
        ->assertJsonPath('data.cancelled', 1)
        ->assertJsonPath('data.expired', 3)
        ->assertJsonPath('data.in_progress', 1);

    actingWithToken($this->admin)->getJson("/api/v1/events/{$this->event->id}/stats")->assertOk();
});

it('shows zeros and a null date while no reconciliation has run', function () {
    actingWithToken($this->organizer)->getJson("/api/v1/events/{$this->event->id}/stats")
        ->assertOk()
        ->assertJsonPath('data.reservations', 0)
        ->assertJsonPath('data.in_progress', 0)
        ->assertJsonPath('data.updated_at', null);
});

it('keeps the event indicators away from other organizers, customers and anonymous callers', function () {
    $this->getJson("/api/v1/events/{$this->event->id}/stats")->assertUnauthorized();
    actingWithToken($this->otherOrganizer)->getJson("/api/v1/events/{$this->event->id}/stats")->assertForbidden();
    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/stats")->assertForbidden();
    actingWithToken($this->admin)->getJson('/api/v1/events/999999/stats')->assertNotFound();
});

it('shows the customer indicators to the customer himself and to the admin only', function () {
    CustomerStats::query()->forceCreate([
        'user_id' => $this->customer->id, 'reservations_count' => 4, 'confirmed_count' => 2,
        'cancelled_count' => 0, 'expired_count' => 1, 'updated_at' => now(),
    ]);

    actingWithToken($this->customer)->getJson("/api/v1/customers/{$this->customer->id}/stats")
        ->assertOk()->assertJsonPath('data.reservations', 4)->assertJsonPath('data.expired', 1)->assertJsonPath('data.in_progress', 1);
    actingWithToken($this->admin)->getJson("/api/v1/customers/{$this->customer->id}/stats")->assertOk();

    actingWithToken($this->other)->getJson("/api/v1/customers/{$this->customer->id}/stats")->assertForbidden();
    actingWithToken($this->organizer)->getJson("/api/v1/customers/{$this->customer->id}/stats")->assertForbidden();
    actingWithToken($this->customer)->getJson("/api/v1/customers/{$this->organizer->id}/stats")->assertNotFound();
});
