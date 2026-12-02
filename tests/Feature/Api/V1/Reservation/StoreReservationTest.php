<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->withCpf('123.456.789-09')->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();

    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $this->sector = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'price_cents' => 10000, 'rows_count' => 1, 'seats_per_row' => 4]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function reserve(User $user, Event $event, array $seatIds)
{
    return actingWithToken($user)->postJson("/api/v1/events/{$event->id}/reservations", ['seat_ids' => $seatIds]);
}

function holdSeat(Seat $seat, User $user, string $state = 'pending'): Reservation
{
    $reservation = Reservation::factory()->state(['user_id' => $user->id, 'event_id' => $seat->event_id])->when(
        $state === 'confirmed', fn ($f) => $f->confirmed()
    )->when(
        $state === 'expired', fn ($f) => $f->expired()
    )->create();

    ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id]);

    return $reservation;
}

it('reserves the seats, copies the prices, sums the total and sets the expiry from the config', function () {
    config(['reservations.ttl_minutes' => 7]);
    $vip = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'VIP', 'price_cents' => 25000, 'rows_count' => 1, 'seats_per_row' => 1]);
    $vipSeat = Seat::query()->where('sector_id', $vip->id)->first();

    $response = reserve($this->customer, $this->event, [$this->seats[0]->id, $vipSeat->id]);

    $response->assertCreated()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.seat_count', 2)
        ->assertJsonPath('data.total_cents', 35000)
        ->assertJsonPath('data.event_id', $this->event->id)
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.label', 'A-1');

    $reservation = Reservation::query()->firstOrFail();
    expect($reservation->user_id)->toBe($this->customer->id)
        ->and($reservation->confirmed_at)->toBeNull()
        ->and((int) round(now()->diffInMinutes($reservation->expires_at, true)))->toBe(7)
        ->and(ReservationItem::query()->pluck('price_cents', 'seat_id')->all())
        ->toBe([$this->seats[0]->id => 10000, $vipSeat->id => 25000]);

    // Mudar o preço do setor depois não altera a reserva.
    $this->sector->update(['price_cents' => 99999]);
    expect($reservation->fresh()->total_cents)->toBe(35000);
});

it('is all or nothing: one occupied seat refuses the whole reservation with 409 and the seat ids', function () {
    holdSeat($this->seats[0], $this->other);

    $response = reserve($this->customer, $this->event, [$this->seats[0]->id, $this->seats[1]->id]);

    $response->assertStatus(409)->assertJsonPath('seat_ids', [$this->seats[0]->id]);
    expect(Reservation::query()->where('user_id', $this->customer->id)->count())->toBe(0)
        ->and(ReservationItem::query()->where('seat_id', $this->seats[1]->id)->exists())->toBeFalse();
});

it('does not let the same person hold the same seat twice', function () {
    reserve($this->customer, $this->event, [$this->seats[0]->id])->assertCreated();

    reserve($this->customer, $this->event, [$this->seats[0]->id])->assertStatus(409);
});

it('refuses a seat that is already sold', function () {
    holdSeat($this->seats[0], $this->other, 'confirmed');

    reserve($this->customer, $this->event, [$this->seats[0]->id])
        ->assertStatus(409)->assertJsonPath('seat_ids', [$this->seats[0]->id]);
});

it('frees a seat when its reservation has expired, even before any cleanup runs', function () {
    $old = holdSeat($this->seats[0], $this->other, 'expired');

    reserve($this->customer, $this->event, [$this->seats[0]->id])->assertCreated();

    // O item vencido foi retirado; o cabeçalho da reserva antiga continua (vira histórico/indicador).
    expect(ReservationItem::query()->where('seat_id', $this->seats[0]->id)->count())->toBe(1)
        ->and(ReservationItem::query()->where('reservation_id', $old->id)->exists())->toBeFalse()
        ->and(Reservation::query()->whereKey($old->id)->exists())->toBeTrue()
        ->and($old->fresh()->state())->toBe('expired');
});

it('keeps a confirmed reservation even if its expires_at has passed', function () {
    $sold = holdSeat($this->seats[0], $this->other, 'confirmed');
    $sold->forceFill(['expires_at' => now()->subHour()])->save();

    reserve($this->customer, $this->event, [$this->seats[0]->id])->assertStatus(409);
});

it('turns a unique-constraint violation into 409 and leaves nothing behind', function () {
    $intruder = Reservation::factory()->state(['user_id' => $this->other->id, 'event_id' => $this->event->id])->create();
    $done = false;

    // Simula a corrida que passou pelas checagens: logo antes do INSERT dos itens, outro processo grava o assento.
    DB::beforeExecuting(function (string $sql) use (&$done, $intruder) {
        if (! $done && str_starts_with($sql, 'insert into `reservation_items`')) {
            $done = true;
            DB::table('reservation_items')->insert([
                'reservation_id' => $intruder->id, 'seat_id' => $this->seats[0]->id, 'price_cents' => 1,
            ]);
        }
    });

    reserve($this->customer, $this->event, [$this->seats[0]->id, $this->seats[1]->id])
        ->assertStatus(409)->assertJsonStructure(['message', 'seat_ids']);

    // O invasor também foi desfeito junto com a transação do teste; o que importa: nada ficou para o comprador.
    expect(Reservation::query()->where('user_id', $this->customer->id)->count())->toBe(0)
        ->and(ReservationItem::query()->where('seat_id', $this->seats[1]->id)->exists())->toBeFalse();
});

it('answers 409, not 500, when the database aborts the transaction by deadlock or lock timeout', function (string $error) {
    DB::beforeExecuting(function (string $sql) use ($error) {
        if (str_starts_with($sql, 'insert into `reservations`')) {
            throw new RuntimeException($error);
        }
    });

    reserve($this->customer, $this->event, [$this->seats[0]->id])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Estes assentos estão sendo disputados agora. Tente novamente.')
        ->assertJsonPath('seat_ids', [$this->seats[0]->id]);

    expect(Reservation::query()->count())->toBe(0);
})->with([
    'deadlock' => 'Deadlock found when trying to get lock; try restarting transaction',
    'lock timeout' => 'Lock wait timeout exceeded; try restarting transaction',
]);

it('has a unique index on the seat of the reservation items', function () {
    $reservation = Reservation::factory()->create();
    $item = ['reservation_id' => $reservation->id, 'seat_id' => $this->seats[0]->id, 'price_cents' => 1];
    DB::table('reservation_items')->insert($item);

    expect(fn () => DB::table('reservation_items')->insert($item))->toThrow(UniqueConstraintViolationException::class);
});

it('requires the CPF on the buyer and holds no seat without it', function () {
    $noCpf = User::factory()->customer()->create();

    reserve($noCpf, $this->event, [$this->seats[0]->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Para reservar, complete o seu cadastro informando o CPF.');

    expect(Reservation::query()->count())->toBe(0);
});

it('only reserves while the sales are open', function () {
    $upcoming = Event::factory()->ownedBy($this->organizer)->create();
    $upcomingSeat = Seat::factory()->create(['event_id' => $upcoming->id, 'sector_id' => Sector::factory()->state(['event_id' => $upcoming->id]), 'number' => 1]);
    $closed = Event::factory()->ownedBy($this->organizer)->past()->create();
    $closedSeat = Seat::factory()->create(['event_id' => $closed->id, 'sector_id' => Sector::factory()->state(['event_id' => $closed->id]), 'number' => 1]);

    reserve($this->customer, $upcoming, [$upcomingSeat->id])
        ->assertUnprocessable()->assertJsonPath('message', 'A venda deste evento ainda não abriu.');
    reserve($this->customer, $closed, [$closedSeat->id])
        ->assertUnprocessable()->assertJsonPath('message', 'A venda deste evento já foi encerrada.');
});

it('validates seat_ids: required, non-empty, integers, distinct and from this event', function () {
    $foreign = Seat::factory()->create(['number' => 77]);

    actingWithToken($this->customer)->postJson("/api/v1/events/{$this->event->id}/reservations", [])
        ->assertUnprocessable()->assertJsonValidationErrors('seat_ids');
    reserve($this->customer, $this->event, [])->assertUnprocessable()->assertJsonValidationErrors('seat_ids');
    reserve($this->customer, $this->event, ['x'])->assertUnprocessable()->assertJsonValidationErrors('seat_ids.0');
    reserve($this->customer, $this->event, [$this->seats[0]->id, $this->seats[0]->id])
        ->assertUnprocessable()->assertJsonValidationErrors('seat_ids.0');
    reserve($this->customer, $this->event, [$this->seats[0]->id, $foreign->id])
        ->assertUnprocessable()->assertJsonValidationErrors('seat_ids');
    reserve($this->customer, $this->event, [999999])->assertUnprocessable()->assertJsonValidationErrors('seat_ids');

    expect(Reservation::query()->count())->toBe(0);
});

it('accepts a large reservation: there is no limit of seats per reservation', function () {
    $big = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Camarote', 'rows_count' => 10, 'seats_per_row' => 10]);
    $ids = Seat::query()->where('sector_id', $big->id)->pluck('id')->all();

    reserve($this->customer, $this->event, $ids)->assertCreated()->assertJsonPath('data.seat_count', 100);
});

it('lets the admin reserve (with a CPF), and refuses organizers and anonymous callers', function () {
    $this->postJson("/api/v1/events/{$this->event->id}/reservations", ['seat_ids' => [$this->seats[1]->id]])->assertUnauthorized();

    reserve($this->admin, $this->event, [$this->seats[0]->id])->assertCreated();
    reserve($this->organizer, $this->event, [$this->seats[1]->id])->assertForbidden();
    actingWithToken($this->customer)->postJson('/api/v1/events/999999/reservations', ['seat_ids' => [1]])->assertNotFound();
});

it('refuses an admin without CPF just like anyone else', function () {
    $admin = User::factory()->admin()->create();

    reserve($admin, $this->event, [$this->seats[0]->id])->assertUnprocessable();
});
