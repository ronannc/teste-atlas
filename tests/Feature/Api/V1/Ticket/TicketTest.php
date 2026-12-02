<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'rows_count' => 1, 'seats_per_row' => 6]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function ticketFor(User $user, Seat $seat, ?Event $event = null): Ticket
{
    $event ??= Event::query()->findOrFail($seat->event_id);
    $reservation = Reservation::factory()->confirmed()->state(['user_id' => $user->id, 'event_id' => $event->id])->create();

    return Ticket::factory()->withCpf()->create([
        'reservation_id' => $reservation->id, 'event_id' => $event->id, 'seat_id' => $seat->id,
        'user_id' => $user->id, 'price_cents' => 5000,
    ]);
}

it('lists only the customer\'s own tickets, with the seat and the masked CPF', function () {
    $mine = ticketFor($this->customer, $this->seats[0]);
    ticketFor($this->other, $this->seats[1]);

    $response = actingWithToken($this->customer)->getJson('/api/v1/tickets')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('data.0.code', $mine->code)
        ->assertJsonPath('data.0.seat.label', 'A-1')
        ->assertJsonPath('data.0.seat.sector_name', 'Pista')
        ->assertJsonPath('data.0.price_cents', 5000)
        ->assertJsonPath('data.0.cpf', '***.982.247-**');

    expect($response->getContent())->not->toContain('52998224725');
});

it('lets the admin list every ticket and filters by event', function () {
    ticketFor($this->customer, $this->seats[0]);
    ticketFor($this->other, $this->seats[1]);
    $otherEvent = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $sector = Sector::factory()->for($otherEvent)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 1]);
    ticketFor($this->customer, Seat::query()->where('sector_id', $sector->id)->first());

    actingWithToken($this->admin)->getJson('/api/v1/tickets')->assertOk()->assertJsonPath('meta.total', 3);
    actingWithToken($this->customer)->getJson("/api/v1/tickets?event_id={$otherEvent->id}")->assertOk()->assertJsonPath('meta.total', 1);
});

it('shows a ticket to its owner, hides it from another customer and lets the admin see it', function () {
    $ticket = ticketFor($this->customer, $this->seats[0]);

    actingWithToken($this->customer)->getJson("/api/v1/tickets/{$ticket->id}")->assertOk()->assertJsonPath('data.id', $ticket->id);
    actingWithToken($this->other)->getJson("/api/v1/tickets/{$ticket->id}")->assertNotFound();
    actingWithToken($this->admin)->getJson("/api/v1/tickets/{$ticket->id}")->assertOk();
});

it('serves the QR code as an SVG that carries only the ticket code', function () {
    $ticket = ticketFor($this->customer, $this->seats[0]);

    $response = actingWithToken($this->customer)->get("/api/v1/tickets/{$ticket->id}/qr")->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('image/svg+xml')
        ->and($response->getContent())->toContain('<svg')
        ->and($response->getContent())->not->toContain('52998224725')
        ->and($response->getContent())->not->toContain($this->customer->name);

    // O mesmo ingresso gera sempre o mesmo QR; outro ingresso gera outro.
    $again = actingWithToken($this->customer)->get("/api/v1/tickets/{$ticket->id}/qr")->getContent();
    $anotherTicket = ticketFor($this->customer, $this->seats[1]);
    $different = actingWithToken($this->customer)->get("/api/v1/tickets/{$anotherTicket->id}/qr")->getContent();

    expect($again)->toBe($response->getContent())->and($different)->not->toBe($response->getContent());
});

it('does not serve the QR code of another customer\'s ticket', function () {
    $ticket = ticketFor($this->customer, $this->seats[0]);

    actingWithToken($this->other)->get("/api/v1/tickets/{$ticket->id}/qr")->assertNotFound();
});

it('refuses organizers and anonymous callers, and validates per_page', function () {
    $ticket = ticketFor($this->customer, $this->seats[0]);

    $this->getJson('/api/v1/tickets')->assertUnauthorized();
    $this->getJson("/api/v1/tickets/{$ticket->id}")->assertUnauthorized();
    $this->get("/api/v1/tickets/{$ticket->id}/qr")->assertUnauthorized();

    actingWithToken($this->organizer)->getJson('/api/v1/tickets')->assertForbidden();
    actingWithToken($this->customer)->getJson('/api/v1/tickets?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('keeps the ticket and its CPF copy when the customer is soft-deleted', function () {
    $ticket = ticketFor($this->customer, $this->seats[0]);

    $this->customer->delete();

    $kept = Ticket::query()->findOrFail($ticket->id);
    expect($kept->cpf)->toBe('52998224725')->and($kept->maskedCpf())->toBe('***.982.247-**');
});
