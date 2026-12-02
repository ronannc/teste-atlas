<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

const WEBHOOK_TOKEN = 'test-webhook-token';

beforeEach(function () {
    config(['services.payments.webhook_token' => WEBHOOK_TOKEN]);
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $this->sector = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'price_cents' => 7000, 'rows_count' => 1, 'seats_per_row' => 4]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function pendingReservation(object $test, array $seatIndexes = [0, 1]): Reservation
{
    $ids = collect($seatIndexes)->map(fn ($i) => $test->seats[$i]->id)->all();
    $id = actingWithToken($test->customer)->postJson("/api/v1/events/{$test->event->id}/reservations", ['seat_ids' => $ids])
        ->assertCreated()->json('data.id');

    return Reservation::query()->findOrFail($id);
}

function webhookConfirm(Reservation|int $reservation, ?string $token = WEBHOOK_TOKEN)
{
    app('auth')->forgetGuards();
    test()->flushHeaders();
    $id = $reservation instanceof Reservation ? $reservation->id : $reservation;
    $call = $token === null ? test() : test()->withToken($token);

    return $call->postJson("/api/v1/webhooks/reservations/{$id}/confirm");
}

it('confirms the reservation and issues one ticket per seat, copying the price and the CPF', function () {
    $reservation = pendingReservation($this);

    $response = webhookConfirm($reservation)->assertOk()
        ->assertJsonPath('data.state', 'confirmed')
        ->assertJsonCount(2, 'data.tickets')
        ->assertJsonPath('data.tickets.0.price_cents', 7000)
        ->assertJsonPath('data.tickets.0.cpf', '***.982.247-**');

    $tickets = Ticket::query()->where('reservation_id', $reservation->id)->get();
    expect($reservation->fresh()->confirmed_at)->not->toBeNull()
        ->and($tickets)->toHaveCount(2)
        ->and($tickets->pluck('seat_id')->sort()->values()->all())->toBe([$this->seats[0]->id, $this->seats[1]->id])
        ->and($tickets->pluck('user_id')->unique()->all())->toBe([$this->customer->id])
        ->and($tickets->pluck('code')->unique())->toHaveCount(2)
        ->and($tickets->every(fn (Ticket $t) => preg_match('/^[0-9a-f]{32}$/', $t->code) === 1))->toBeTrue()
        // O CPF fica criptografado no banco (não é o número cru) e acompanhado do hash.
        ->and(DB::table('tickets')->value('cpf'))->not->toContain('52998224725')
        ->and($tickets->first()->cpf)->toBe('52998224725')
        ->and($tickets->first()->cpf_hash)->toBe(Ticket::hashCpf('52998224725'))
        ->and($response->getContent())->not->toContain('52998224725');

    // O assento passa a `sold` na listagem.
    $status = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats")->json('data.*.status');
    expect($status)->toBe(['sold', 'sold', 'available', 'available']);
});

it('is idempotent: repeating the webhook returns the same tickets and creates no others', function () {
    $reservation = pendingReservation($this);

    $first = webhookConfirm($reservation)->assertOk()->json('data.tickets.*.id');
    $second = webhookConfirm($reservation)->assertOk()->json('data.tickets.*.id');

    expect($second)->toBe($first)->and(Ticket::query()->count())->toBe(2);
});

it('cannot issue two tickets for the same seat of the same purchase (unique index)', function () {
    $reservation = pendingReservation($this, [0]);
    webhookConfirm($reservation)->assertOk();

    $ticket = Ticket::query()->firstOrFail();

    expect(fn () => Ticket::factory()->create([
        'reservation_id' => $ticket->reservation_id, 'seat_id' => $ticket->seat_id,
        'event_id' => $ticket->event_id, 'user_id' => $ticket->user_id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('rejects a missing, wrong or unconfigured webhook token with 401, even for a reservation that does not exist', function () {
    $reservation = pendingReservation($this);

    webhookConfirm($reservation, null)->assertUnauthorized();
    webhookConfirm($reservation, 'wrong')->assertUnauthorized();
    webhookConfirm(999999, null)->assertUnauthorized();

    config(['services.payments.webhook_token' => null]);
    webhookConfirm($reservation, 'qualquer')->assertUnauthorized();
    config(['services.payments.webhook_token' => '']);
    webhookConfirm($reservation, 'x')->assertUnauthorized();

    expect(Ticket::query()->count())->toBe(0)->and($reservation->fresh()->confirmed_at)->toBeNull();
});

it('lets an admin confirm with the login token, and refuses logged customers and organizers', function () {
    $reservation = pendingReservation($this);

    $customerToken = $this->customer->createToken('t')->plainTextToken;
    $organizerToken = $this->organizer->createToken('t')->plainTextToken;
    webhookConfirm($reservation, $customerToken)->assertForbidden();
    webhookConfirm($reservation, $organizerToken)->assertForbidden();
    expect($reservation->fresh()->confirmed_at)->toBeNull();

    webhookConfirm($reservation, $this->admin->createToken('t')->plainTextToken)->assertOk()
        ->assertJsonPath('data.state', 'confirmed');
});

it('answers 404 to an unknown reservation (with a valid token)', function () {
    webhookConfirm(999999)->assertNotFound();
});

it('answers 409 when the payment arrives after the reservation expired, and issues nothing', function () {
    $reservation = pendingReservation($this);
    $reservation->forceFill(['expires_at' => now()->subSecond()])->save();

    webhookConfirm($reservation)->assertStatus(409)
        ->assertJsonPath('message', 'A reserva venceu antes da confirmação do pagamento.');

    expect(Ticket::query()->count())->toBe(0)->and($reservation->fresh()->confirmed_at)->toBeNull();
});

it('answers 409 for a cancelled reservation', function () {
    $reservation = Reservation::factory()->cancelled()->state(['user_id' => $this->customer->id, 'event_id' => $this->event->id])->create();

    webhookConfirm($reservation)->assertStatus(409)->assertJsonPath('message', 'Esta reserva foi cancelada.');
});

it('answers 409 when the seats of the reservation are gone (someone took them over)', function () {
    $reservation = pendingReservation($this);
    ReservationItem::query()->where('reservation_id', $reservation->id)->first()->delete();

    webhookConfirm($reservation)->assertStatus(409);

    expect(Ticket::query()->count())->toBe(0)->and($reservation->fresh()->confirmed_at)->toBeNull();
});

it('refuses to confirm when the buyer has no CPF', function () {
    $reservation = pendingReservation($this);
    $this->customer->setCpf(null);
    $this->customer->save();

    webhookConfirm($reservation)->assertUnprocessable();

    expect(Ticket::query()->count())->toBe(0);
});

it('does not let a seat release delete the item of a reservation that was confirmed in the meantime', function () {
    // Reserva vencida e não confirmada, ainda com o item (a rotina de limpeza não rodou).
    $old = Reservation::factory()->expired()->state(['user_id' => $this->customer->id, 'event_id' => $this->event->id])->create();
    ReservationItem::factory()->create(['reservation_id' => $old->id, 'seat_id' => $this->seats[0]->id]);
    $buyer = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $done = false;

    // Simula a confirmação gravada entre o SELECT e o DELETE do pedido que quer o assento.
    DB::beforeExecuting(function (string $sql) use (&$done, $old) {
        if (! $done && str_starts_with($sql, 'delete from `reservation_items`')) {
            $done = true;
            DB::table('reservations')->where('id', $old->id)->update(['confirmed_at' => now()]);
        }
    });

    actingWithToken($buyer)->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[0]->id]])
        ->assertStatus(409);

    expect(ReservationItem::query()->where('seat_id', $this->seats[0]->id)->value('reservation_id'))->toBe($old->id);
});
