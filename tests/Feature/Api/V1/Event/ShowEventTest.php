<?php

use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
});

it('lets the admin, the customer and the owner see an event', function () {
    $event = Event::factory()->ownedBy($this->organizer)->create(['name' => 'Show']);

    foreach ([$this->admin, $this->customer, $this->organizer] as $viewer) {
        actingWithToken($viewer)->getJson("/api/v1/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Show')
            ->assertJsonPath('data.id', $event->id);
    }
});

it('shows the organizer id only to the admin and to the owner', function () {
    $event = Event::factory()->ownedBy($this->organizer)->create();

    actingWithToken($this->admin)->getJson("/api/v1/events/{$event->id}")->assertJsonPath('data.organizer_id', $this->organizer->id);
    actingWithToken($this->organizer)->getJson("/api/v1/events/{$event->id}")->assertJsonPath('data.organizer_id', $this->organizer->id);
    actingWithToken($this->customer)->getJson("/api/v1/events/{$event->id}")->assertJsonMissingPath('data.organizer_id');
});

it('computes the sales status in the three states', function () {
    $upcoming = Event::factory()->ownedBy($this->organizer)->create();
    $open = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $closed = Event::factory()->ownedBy($this->organizer)->past()->create();

    actingWithToken($this->customer)->getJson("/api/v1/events/{$upcoming->id}")->assertJsonPath('data.sales_status', 'upcoming');
    actingWithToken($this->customer)->getJson("/api/v1/events/{$open->id}")->assertJsonPath('data.sales_status', 'open');
    actingWithToken($this->customer)->getJson("/api/v1/events/{$closed->id}")->assertJsonPath('data.sales_status', 'closed');
});

it('flips from upcoming to open exactly when the sale opens', function () {
    $event = Event::factory()->ownedBy($this->organizer)->create([
        'sales_open_at' => now()->addMinutes(5),
        'starts_at' => now()->addDays(2),
    ]);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$event->id}")->assertJsonPath('data.sales_status', 'upcoming');

    $this->travel(6)->minutes();

    actingWithToken($this->customer)->getJson("/api/v1/events/{$event->id}")->assertJsonPath('data.sales_status', 'open');
});
