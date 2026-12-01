<?php

use App\Models\Event;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
});

it('lets the owner and the admin remove an event before the sale opens, with its sectors and seats', function () {
    $event = Event::factory()->ownedBy($this->organizer)->create();
    Sector::factory()->for($event)->withSeats()->create(['rows_count' => 2, 'seats_per_row' => 5]);

    expect(Seat::count())->toBe(10);

    actingWithToken($this->organizer)->deleteJson("/api/v1/events/{$event->id}")->assertNoContent();

    expect(Event::count())->toBe(0)->and(Sector::count())->toBe(0)->and(Seat::count())->toBe(0);

    $other = Event::factory()->ownedBy($this->organizer)->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/events/{$other->id}")->assertNoContent();
});

it('refuses to remove an event once the sale has opened', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();

    actingWithToken($this->organizer)->deleteJson("/api/v1/events/{$event->id}")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A venda deste evento já abriu: o evento não pode mais ser removido.');

    actingWithToken($this->admin)->deleteJson("/api/v1/events/{$event->id}")->assertUnprocessable();

    expect($event->fresh())->not->toBeNull();
});

it('forbids customers and other organizers', function () {
    $event = Event::factory()->ownedBy($this->organizer)->create();
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($other)->deleteJson("/api/v1/events/{$event->id}")->assertForbidden();
    actingWithToken($customer)->deleteJson("/api/v1/events/{$event->id}")->assertForbidden();

    expect($event->fresh())->not->toBeNull();
});
