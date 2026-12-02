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
    $this->customer = User::factory()->customer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
});

it('lists the seats with label, sector, price and the available status', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'price_cents' => 12000, 'rows_count' => 1, 'seats_per_row' => 2]);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.label', 'A-1')
        ->assertJsonPath('data.0.row', 'A')
        ->assertJsonPath('data.0.number', 1)
        ->assertJsonPath('data.0.sector_name', 'Pista')
        ->assertJsonPath('data.0.price_cents', 12000)
        ->assertJsonPath('data.0.status', 'available');
});

it('orders by sector, then row (Z before AA), then number', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Primeiro', 'rows_count' => 28, 'seats_per_row' => 2]);
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Segundo', 'rows_count' => 1, 'seats_per_row' => 1]);

    $labels = actingWithToken($this->customer)
        ->getJson("/api/v1/events/{$this->event->id}/seats?per_page=100")->json('data.*.label');

    expect($labels)->toHaveCount(57)
        ->and($labels[0])->toBe('A-1')
        ->and($labels[1])->toBe('A-2')
        ->and($labels[2])->toBe('B-1')
        ->and($labels[50])->toBe('Z-1')
        ->and($labels[52])->toBe('AA-1')
        ->and($labels[55])->toBe('AB-2')
        ->and($labels[56])->toBe('A-1');
});

it('filters by sector and by row, accepting lowercase', function () {
    $a = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'A', 'rows_count' => 2, 'seats_per_row' => 3]);
    $b = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'B', 'rows_count' => 2, 'seats_per_row' => 3]);

    $bySector = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?sector_id={$b->id}")->json('data');
    $byRow = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?row=b")->json('data');
    $both = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?sector_id={$a->id}&row=A")->json('data');

    expect($bySector)->toHaveCount(6)
        ->and(collect($bySector)->pluck('sector_id')->unique()->all())->toBe([$b->id])
        ->and($byRow)->toHaveCount(6)
        ->and(collect($byRow)->pluck('row')->unique()->all())->toBe(['B'])
        ->and($both)->toHaveCount(3);
});

it('rejects a sector that belongs to another event', function () {
    $foreign = Sector::factory()->for(Event::factory()->ownedBy($this->organizer))->create();

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?sector_id={$foreign->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('sector_id');
});

it('never mixes in seats from other events', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 2]);
    Sector::factory()->for(Event::factory()->ownedBy($this->organizer))->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 9]);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")
        ->assertOk()->assertJsonPath('meta.total', 2);
});

it('paginates with 15 per page by default and caps per_page at 100', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 4, 'seats_per_row' => 10]);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")
        ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 40);
    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?per_page=101")
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('follows the event visibility: admin, owner and customer in; another organizer out', function () {
    $other = User::factory()->organizer()->create();

    actingWithToken($this->admin)->getJson("/api/v1/events/{$this->event->id}/seats")->assertOk();
    actingWithToken($this->organizer)->getJson("/api/v1/events/{$this->event->id}/seats")->assertOk();
    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")->assertOk();
    actingWithToken($other)->getJson("/api/v1/events/{$this->event->id}/seats")->assertForbidden();
});

it('requires authentication and an existing event', function () {
    $this->getJson("/api/v1/events/{$this->event->id}/seats")->assertUnauthorized();

    actingWithToken($this->customer)->getJson('/api/v1/events/999999/seats')->assertNotFound();
});

function holdSeatOf(Seat $seat, User $buyer, string $state): void
{
    $reservation = Reservation::factory()
        ->state(['user_id' => $buyer->id, 'event_id' => $seat->event_id])
        ->when($state === 'sold', fn ($f) => $f->confirmed())
        ->when($state === 'expired', fn ($f) => $f->expired())
        ->create();

    ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id]);
}

it('shows available, reserved and sold, and treats an expired reservation as available', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 4]);
    $seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
    holdSeatOf($seats[1], $this->customer, 'pending');
    holdSeatOf($seats[2], $this->customer, 'sold');
    holdSeatOf($seats[3], $this->customer, 'expired');

    $status = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")
        ->assertOk()->json('data.*.status');

    expect($status)->toBe(['available', 'reserved', 'sold', 'available']);
});

it('filters by status', function () {
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 4]);
    $seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
    holdSeatOf($seats[1], $this->customer, 'pending');
    holdSeatOf($seats[2], $this->customer, 'sold');
    holdSeatOf($seats[3], $this->customer, 'expired');

    $labels = fn (string $status) => actingWithToken($this->customer)
        ->getJson("/api/v1/events/{$this->event->id}/seats?status={$status}")->assertOk()->json('data.*.label');

    expect($labels('available'))->toBe(['A-1', 'A-4'])
        ->and($labels('reserved'))->toBe(['A-2'])
        ->and($labels('sold'))->toBe(['A-3']);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?status=foo")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});
