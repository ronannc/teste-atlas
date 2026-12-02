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
    config(['services.payments.webhook_token' => 'cancel-test-token']);
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'rows_count' => 1, 'seats_per_row' => 4]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

/** Compra completa pela API: reserva e confirmação pelo webhook. */
function confirmedPurchase(object $test, User $buyer, array $seatIndexes = [0, 1]): Reservation
{
    $ids = collect($seatIndexes)->map(fn ($i) => $test->seats[$i]->id)->all();
    $id = actingWithToken($buyer)->postJson("/api/v1/events/{$test->event->id}/reservations", ['seat_ids' => $ids])
        ->assertCreated()->json('data.id');

    app('auth')->forgetGuards();
    $test->flushHeaders();
    $test->withToken('cancel-test-token')->postJson("/api/v1/webhooks/reservations/{$id}/confirm")->assertOk();

    return Reservation::query()->findOrFail($id);
}

function cancelPurchase(User $user, Reservation $reservation)
{
    return actingWithToken($user)->postJson("/api/v1/reservations/{$reservation->id}/cancel");
}

it('cancels the purchase: tickets invalidated, seats freed at once, header kept for reports', function () {
    $purchase = confirmedPurchase($this, $this->customer);
    expect(Ticket::query()->count())->toBe(2);

    cancelPurchase($this->customer, $purchase)->assertOk()
        ->assertJsonPath('data.state', 'cancelled')
        ->assertJsonPath('data.items', [])
        ->assertJsonPath('data.tickets', []);

    $fresh = $purchase->fresh();
    expect($fresh->cancelled_at)->not->toBeNull()
        ->and($fresh->confirmed_at)->not->toBeNull()
        ->and($fresh->seat_count)->toBe(2)
        ->and(Ticket::query()->count())->toBe(0)
        ->and(ReservationItem::query()->count())->toBe(0);

    $status = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")->json('data.*.status');
    expect($status)->toBe(['available', 'available', 'available', 'available']);
});

it('lets someone else buy the freed seat right after the cancellation', function () {
    $purchase = confirmedPurchase($this, $this->customer, [0]);

    actingWithToken($this->other)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->assertStatus(409);

    cancelPurchase($this->customer, $purchase)->assertOk();

    actingWithToken($this->other)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->assertCreated();
});

it('cancels only that purchase, leaving other tickets and seats alone', function () {
    $mine = confirmedPurchase($this, $this->customer, [0]);
    $theirs = confirmedPurchase($this, $this->other, [1]);

    cancelPurchase($this->customer, $mine)->assertOk();

    expect(Ticket::query()->pluck('reservation_id')->all())->toBe([$theirs->id])
        ->and(ReservationItem::query()->pluck('seat_id')->all())->toBe([$this->seats[1]->id]);
});

it('refuses to cancel a reservation that is not confirmed or is already cancelled', function () {
    $pending = actingWithToken($this->customer)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->json('data.id');
    $expired = Reservation::factory()->expired()->state(['user_id' => $this->customer->id, 'event_id' => $this->event->id])->create();
    $purchase = confirmedPurchase($this, $this->customer, [1]);
    cancelPurchase($this->customer, $purchase)->assertOk();

    actingWithToken($this->customer)->postJson("/api/v1/reservations/{$pending}/cancel")
        ->assertUnprocessable()->assertJsonPath('message', 'Só uma compra confirmada pode ser cancelada.');
    cancelPurchase($this->customer, $expired)->assertUnprocessable();
    cancelPurchase($this->customer, $purchase)
        ->assertUnprocessable()->assertJsonPath('message', 'Esta compra já foi cancelada.');

    // A reserva pendente continua segurando o assento.
    expect(ReservationItem::query()->where('seat_id', $this->seats[0]->id)->exists())->toBeTrue();
});

it('lets the customer cancel until the event starts (deadline 0) and not after', function () {
    $purchase = confirmedPurchase($this, $this->customer);
    $this->event->forceFill(['starts_at' => now()->subMinute()])->save();

    cancelPurchase($this->customer, $purchase)
        ->assertUnprocessable()->assertJsonPath('message', 'O prazo para cancelar esta compra terminou.');

    expect(Ticket::query()->count())->toBe(2)->and($purchase->fresh()->cancelled_at)->toBeNull();

    $this->event->forceFill(['starts_at' => now()->addMinute()])->save();
    cancelPurchase($this->customer, $purchase)->assertOk();
});

it('applies the configured deadline in days before the event', function () {
    config(['reservations.cancellation_deadline_days' => 2]);
    $purchase = confirmedPurchase($this, $this->customer);

    // Faltam 36 h para o início: o prazo (48 h antes) já passou.
    $this->event->forceFill(['starts_at' => now()->addHours(36)])->save();
    cancelPurchase($this->customer, $purchase)->assertUnprocessable();

    // Faltam 49 h: ainda dentro do prazo.
    $this->event->forceFill(['starts_at' => now()->addHours(49)])->save();
    cancelPurchase($this->customer, $purchase)->assertOk();
});

it('lets the admin cancel any purchase, even after the deadline', function () {
    $purchase = confirmedPurchase($this, $this->customer);
    $this->event->forceFill(['starts_at' => now()->subDay()])->save();

    cancelPurchase($this->admin, $purchase)->assertOk()->assertJsonPath('data.state', 'cancelled');
});

it('answers 404 to another customer, 403 to organizers and 401 to anonymous callers', function () {
    $purchase = confirmedPurchase($this, $this->customer);

    $this->flushHeaders();
    $this->postJson("/api/v1/reservations/{$purchase->id}/cancel")->assertUnauthorized();
    cancelPurchase($this->other, $purchase)->assertNotFound();
    cancelPurchase($this->organizer, $purchase)->assertNotFound();
    actingWithToken($this->customer)->postJson('/api/v1/reservations/999999/cancel')->assertNotFound();

    expect(Ticket::query()->count())->toBe(2);
});

it('makes the webhook answer 409 for a cancelled purchase', function () {
    $purchase = confirmedPurchase($this, $this->customer);
    cancelPurchase($this->customer, $purchase)->assertOk();

    app('auth')->forgetGuards();
    $this->flushHeaders();
    $this->withToken('cancel-test-token')->postJson("/api/v1/webhooks/reservations/{$purchase->id}/confirm")->assertStatus(409);
});
