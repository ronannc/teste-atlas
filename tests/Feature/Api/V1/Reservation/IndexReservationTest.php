<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 6]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function reservationFor(User $user, Event $event, string $state = 'pending'): Reservation
{
    return Reservation::factory()
        ->state(['user_id' => $user->id, 'event_id' => $event->id])
        ->when($state === 'confirmed', fn ($f) => $f->confirmed())
        ->when($state === 'cancelled', fn ($f) => $f->cancelled())
        ->when($state === 'expired', fn ($f) => $f->expired())
        ->create();
}

it('lists only the customer\'s own reservations, newest first', function () {
    $mine = reservationFor($this->customer, $this->event);
    $mine2 = reservationFor($this->customer, $this->event);
    reservationFor($this->other, $this->event);

    $ids = actingWithToken($this->customer)->getJson('/api/v1/reservations')
        ->assertOk()->assertJsonPath('meta.total', 2)->json('data.*.id');

    expect($ids)->toBe([$mine2->id, $mine->id]);
});

it('lets the admin see every reservation', function () {
    reservationFor($this->customer, $this->event);
    reservationFor($this->other, $this->event);

    actingWithToken($this->admin)->getJson('/api/v1/reservations')->assertOk()->assertJsonPath('meta.total', 2);
});

it('filters by state and by event', function () {
    $otherEvent = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    reservationFor($this->customer, $this->event, 'pending');
    reservationFor($this->customer, $this->event, 'confirmed');
    reservationFor($this->customer, $this->event, 'cancelled');
    reservationFor($this->customer, $this->event, 'expired');
    reservationFor($this->customer, $otherEvent, 'pending');

    $states = fn (string $query) => actingWithToken($this->customer)->getJson("/api/v1/reservations?{$query}")
        ->assertOk()->json('data.*.state');

    expect($states('state=pending'))->toBe(['pending', 'pending'])
        ->and($states('state=confirmed'))->toBe(['confirmed'])
        ->and($states('state=cancelled'))->toBe(['cancelled'])
        ->and($states('state=expired'))->toBe(['expired'])
        ->and($states("event_id={$otherEvent->id}"))->toBe(['pending']);
});

it('still lists an expired reservation, now without seats', function () {
    $expired = reservationFor($this->customer, $this->event, 'expired');
    ReservationItem::factory()->create(['reservation_id' => $expired->id, 'seat_id' => $this->seats[0]->id]);
    ReservationItem::query()->where('reservation_id', $expired->id)->delete(); // o que a rotina de limpeza faz

    actingWithToken($this->customer)->getJson("/api/v1/reservations/{$expired->id}")
        ->assertOk()->assertJsonPath('data.state', 'expired')->assertJsonPath('data.items', []);
});

it('shows a reservation with its seats to the owner', function () {
    $reservation = reservationFor($this->customer, $this->event);
    ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $this->seats[2]->id, 'price_cents' => 5000]);

    actingWithToken($this->customer)->getJson("/api/v1/reservations/{$reservation->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $reservation->id)
        ->assertJsonPath('data.items.0.label', 'A-3')
        ->assertJsonPath('data.items.0.price_cents', 5000);
});

it('answers 404 to another customer and lets the admin see any reservation', function () {
    $reservation = reservationFor($this->customer, $this->event);

    actingWithToken($this->other)->getJson("/api/v1/reservations/{$reservation->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson("/api/v1/reservations/{$reservation->id}")->assertOk();
});

it('refuses organizers and anonymous callers, and validates the filters', function () {
    $this->getJson('/api/v1/reservations')->assertUnauthorized();
    $this->getJson('/api/v1/reservations/1')->assertUnauthorized();
    actingWithToken($this->organizer)->getJson('/api/v1/reservations')->assertForbidden();

    actingWithToken($this->customer)->getJson('/api/v1/reservations?state=foo')->assertUnprocessable()->assertJsonValidationErrors('state');
    actingWithToken($this->customer)->getJson('/api/v1/reservations?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('paginates with 15 per page by default', function () {
    Reservation::factory()->count(20)->state(['user_id' => $this->customer->id, 'event_id' => $this->event->id])->create();

    actingWithToken($this->customer)->getJson('/api/v1/reservations')
        ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 20);
});
