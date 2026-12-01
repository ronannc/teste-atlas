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
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
});

it('removes the sector together with its seats, leaving the other sectors alone', function () {
    $remove = Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 2, 'seats_per_row' => 5]);
    $keep = Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 4]);

    actingWithToken($this->organizer)
        ->deleteJson("/api/v1/events/{$this->event->id}/sectors/{$remove->id}")
        ->assertNoContent();

    expect(Sector::find($remove->id))->toBeNull()
        ->and(Seat::where('sector_id', $remove->id)->count())->toBe(0)
        ->and(Seat::where('sector_id', $keep->id)->count())->toBe(4);
});

it('lets the admin remove a sector', function () {
    $sector = Sector::factory()->for($this->event)->create();

    actingWithToken($this->admin)
        ->deleteJson("/api/v1/events/{$this->event->id}/sectors/{$sector->id}")
        ->assertNoContent();
});

it('closes the map once the sale has opened', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $sector = Sector::factory()->for($event)->withSeats()->create();

    actingWithToken($this->organizer)
        ->deleteJson("/api/v1/events/{$event->id}/sectors/{$sector->id}")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A venda deste evento já abriu: o mapa de assentos não pode mais ser alterado.');

    expect($sector->fresh())->not->toBeNull()->and(Seat::count())->toBe(6);
});

it('forbids customers and other organizers', function () {
    $sector = Sector::factory()->for($this->event)->create();
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($other)->deleteJson("/api/v1/events/{$this->event->id}/sectors/{$sector->id}")->assertForbidden();
    actingWithToken($customer)->deleteJson("/api/v1/events/{$this->event->id}/sectors/{$sector->id}")->assertForbidden();

    expect($sector->fresh())->not->toBeNull();
});
