<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    config(['services.payments.webhook_token' => 'remove-test-token']);
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 4]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function reserveSeats(object $test, User $buyer, array $indexes): int
{
    $ids = collect($indexes)->map(fn ($i) => $test->seats[$i]->id)->all();

    return actingWithToken($buyer)->postJson("/api/v1/events/{$test->event->id}/reservations", ['seat_ids' => $ids])
        ->assertCreated()->json('data.id');
}

function confirmViaWebhook(object $test, int $id)
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken('remove-test-token')->postJson("/api/v1/webhooks/reservations/{$id}/confirm");
}

it('closes the pending reservations of the removed customer and frees their seats', function () {
    $pending = reserveSeats($this, $this->customer, [0, 1]);

    actingWithToken($this->admin)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertNoContent();

    $reservation = Reservation::query()->findOrFail($pending);
    expect(ReservationItem::query()->count())->toBe(0)
        ->and($reservation->state())->toBe('expired')
        ->and($reservation->expires_at->lte(now()))->toBeTrue();

    // Outro cliente consegue reservar os assentos liberados.
    actingWithToken($this->other)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->assertCreated();

    // E um pagamento que chegue depois para a reserva encerrada é recusado.
    confirmViaWebhook($this, $pending)->assertStatus(409);
});

it('never touches a confirmed purchase: the seat stays sold and the ticket stays valid with its own CPF', function () {
    $purchase = reserveSeats($this, $this->customer, [0]);
    confirmViaWebhook($this, $purchase)->assertOk();
    $pending = reserveSeats($this, $this->customer, [1]);

    actingWithToken($this->admin)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertNoContent();

    $ticket = Ticket::query()->firstOrFail();
    expect($ticket->user_id)->toBe($this->customer->id)
        ->and($ticket->cpf)->toBe('52998224725')
        ->and(Reservation::query()->findOrFail($purchase)->state())->toBe('confirmed')
        ->and(ReservationItem::query()->pluck('seat_id')->all())->toBe([$this->seats[0]->id])
        ->and(Reservation::query()->findOrFail($pending)->state())->toBe('expired');

    // O assento comprado continua vendido: ninguém reserva.
    actingWithToken($this->other)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->assertStatus(409);

    $status = actingWithToken($this->other)->getJson("/api/v1/events/{$this->event->id}/seats")->json('data.*.status');
    expect($status)->toBe(['sold', 'available', 'available', 'available']);
});

it('leaves the reservations of other customers alone', function () {
    reserveSeats($this, $this->customer, [0]);
    $others = reserveSeats($this, $this->other, [1]);

    actingWithToken($this->customer)
        ->deleteJson("/api/v1/customers/{$this->customer->id}", ['password' => 'password'])->assertNoContent();

    expect(Reservation::query()->findOrFail($others)->state())->toBe('pending')
        ->and(ReservationItem::query()->pluck('seat_id')->all())->toBe([$this->seats[1]->id]);
});

it('removes a customer with no reservations as before', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertNoContent();

    expect(User::query()->find($this->customer->id))->toBeNull();
});
