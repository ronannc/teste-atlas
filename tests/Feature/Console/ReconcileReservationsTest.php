<?php

use App\Models\CustomerStats;
use App\Models\Event;
use App\Models\EventStats;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\StatsReconciliation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->other = User::factory()->customer()->withCpf('111.444.777-35')->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 8]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function reservationWithItem(object $test, User $user, Seat $seat, string $state = 'pending', ?Event $event = null): Reservation
{
    $reservation = Reservation::factory()
        ->state(['user_id' => $user->id, 'event_id' => ($event ?? $test->event)->id])
        ->when($state === 'confirmed', fn ($f) => $f->confirmed())
        ->when($state === 'cancelled', fn ($f) => $f->cancelled())
        ->when($state === 'expired', fn ($f) => $f->expired())
        ->create();

    if ($state !== 'cancelled') {
        ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id]);
    }

    return $reservation;
}

function reconcile(): void
{
    test()->artisan('reservations:reconcile')->assertSuccessful();
}

it('releases the items of expired, unconfirmed reservations and keeps the header', function () {
    $expired = reservationWithItem($this, $this->customer, $this->seats[0], 'expired');
    $pending = reservationWithItem($this, $this->customer, $this->seats[1], 'pending');
    $confirmed = reservationWithItem($this, $this->customer, $this->seats[2], 'confirmed');
    // Confirmada, com o prazo vencido: nunca é liberada.
    $confirmedLate = reservationWithItem($this, $this->customer, $this->seats[3], 'confirmed');
    $confirmedLate->forceFill(['expires_at' => now()->subDay()])->save();

    reconcile();

    expect(ReservationItem::query()->pluck('reservation_id')->sort()->values()->all())
        ->toBe(collect([$pending->id, $confirmed->id, $confirmedLate->id])->sort()->values()->all())
        ->and(Reservation::query()->whereKey($expired->id)->exists())->toBeTrue();
});

it('does not rescan items it cannot delete: confirmed purchases with an old expiry are left alone quickly', function () {
    foreach ([0, 1, 2] as $i) {
        reservationWithItem($this, $this->customer, $this->seats[$i], 'confirmed')->forceFill(['expires_at' => now()->subDay()])->save();
    }
    DB::enableQueryLog();

    reconcile();

    expect(count(DB::getQueryLog()))->toBeLessThan(60)->and(ReservationItem::query()->count())->toBe(3);
});

it('releases more than one batch of expired items, up to the last one', function () {
    $sector = Sector::query()->where('event_id', $this->event->id)->firstOrFail();
    $reservation = Reservation::factory()->expired()->state(['user_id' => $this->customer->id, 'event_id' => $this->event->id, 'seat_count' => 1001])->create();

    // 1.001 itens: o lote é de 1.000, então o último só some na segunda volta.
    DB::table('seats')->insert(array_map(
        fn (int $n) => ['event_id' => $this->event->id, 'sector_id' => $sector->id, 'row_label' => 'Z', 'number' => $n],
        range(1, 1001),
    ));
    DB::table('reservation_items')->insert(DB::table('seats')->where('row_label', 'Z')->pluck('id')->map(fn ($seatId) => [
        'reservation_id' => $reservation->id, 'seat_id' => $seatId, 'price_cents' => 1,
    ])->all());
    expect(ReservationItem::query()->count())->toBe(1001);

    reconcile();

    expect(ReservationItem::query()->count())->toBe(0)->and(Reservation::query()->whereKey($reservation->id)->exists())->toBeTrue();
});

it('recounts the four indicators of the event and of the customer from the reservation dates', function () {
    reservationWithItem($this, $this->customer, $this->seats[0], 'pending');
    reservationWithItem($this, $this->customer, $this->seats[1], 'confirmed');
    // Com o tempo, o prazo original de toda compra confirmada passa: ela NÃO vira "expirada".
    reservationWithItem($this, $this->customer, $this->seats[2], 'confirmed')->forceFill(['expires_at' => now()->subDay()])->save();
    reservationWithItem($this, $this->customer, $this->seats[3], 'cancelled');
    reservationWithItem($this, $this->customer, $this->seats[4], 'expired');
    reservationWithItem($this, $this->other, $this->seats[5], 'expired');

    reconcile();

    $event = EventStats::query()->findOrFail($this->event->id);
    $mine = CustomerStats::query()->findOrFail($this->customer->id);
    $theirs = CustomerStats::query()->findOrFail($this->other->id);

    // Reservas 6, confirmadas 3 (a cancelada foi confirmada antes), canceladas 1, expiradas 2.
    expect([$event->reservations_count, $event->confirmed_count, $event->cancelled_count, $event->expired_count])->toBe([6, 3, 1, 2])
        ->and([$mine->reservations_count, $mine->confirmed_count, $mine->cancelled_count, $mine->expired_count])->toBe([5, 3, 1, 1])
        ->and([$theirs->reservations_count, $theirs->confirmed_count, $theirs->cancelled_count, $theirs->expired_count])->toBe([1, 0, 0, 1])
        ->and($event->updated_at)->not->toBeNull();
});

it('is idempotent: running twice leaves the same numbers', function () {
    reservationWithItem($this, $this->customer, $this->seats[0], 'confirmed');
    reservationWithItem($this, $this->customer, $this->seats[1], 'expired');

    reconcile();
    $first = EventStats::query()->findOrFail($this->event->id)->only(['reservations_count', 'confirmed_count', 'cancelled_count', 'expired_count']);
    reconcile();
    reconcile();

    expect(EventStats::query()->findOrFail($this->event->id)->only(['reservations_count', 'confirmed_count', 'cancelled_count', 'expired_count']))->toBe($first)
        ->and(EventStats::query()->count())->toBe(1);
});

it('counts a reservation that only expired, with no other change, in the next run', function () {
    $this->travelTo(now()->startOfMinute());
    $pending = reservationWithItem($this, $this->customer, $this->seats[0], 'pending');
    $pending->forceFill(['expires_at' => now()->addMinutes(30)])->save();
    reconcile();
    expect(EventStats::query()->findOrFail($this->event->id)->expired_count)->toBe(0);

    // Fora da folga da marca d'água (a reserva não muda desde o início): só a janela de vencimento a inclui.
    $this->travel(5)->minutes();
    reconcile();
    expect(EventStats::query()->findOrFail($this->event->id)->expired_count)->toBe(0);

    $this->travel(26)->minutes();
    reconcile();

    expect(EventStats::query()->findOrFail($this->event->id)->expired_count)->toBe(1)
        ->and(CustomerStats::query()->findOrFail($this->customer->id)->expired_count)->toBe(1)
        ->and(ReservationItem::query()->where('reservation_id', $pending->id)->exists())->toBeFalse();
});

it('only recalculates what changed since the last run, but a later change heals it', function () {
    $other = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $otherSeat = Seat::factory()->create(['event_id' => $other->id, 'sector_id' => Sector::factory()->state(['event_id' => $other->id]), 'number' => 1]);
    reservationWithItem($this, $this->customer, $this->seats[0], 'confirmed');
    reservationWithItem($this, $this->customer, $otherSeat, 'confirmed', $other);
    reconcile();

    // A folga de 1 minuto da marca d'água faz a execução seguinte recalcular de novo o que acabou de mudar.
    // Depois de uma execução fora dessa janela, o que não mudou deixa de ser tocado.
    $this->travel(5)->minutes();
    reconcile();

    // Adultera o indicador do outro evento. Só o evento principal tem reserva alterada a seguir.
    EventStats::query()->whereKey($other->id)->update(['confirmed_count' => 99]);
    $this->travel(5)->minutes();
    reservationWithItem($this, $this->other, $this->seats[1], 'confirmed');
    reconcile();

    expect(EventStats::query()->findOrFail($this->event->id)->confirmed_count)->toBe(2)
        ->and(EventStats::query()->findOrFail($other->id)->confirmed_count)->toBe(99);

    // Quando o outro evento muda, ele é recalculado e o número volta a ser o real.
    $this->travel(5)->minutes();
    Reservation::query()->where('event_id', $other->id)->first()->touch();
    reconcile();

    expect(EventStats::query()->findOrFail($other->id)->confirmed_count)->toBe(1);
});

it('records every run and the last finished one is the starting point of the next', function () {
    reconcile();
    reconcile();

    $runs = StatsReconciliation::query()->get();
    expect($runs)->toHaveCount(2)
        ->and($runs->every(fn ($run) => $run->finished_at !== null))->toBeTrue();
});

it('does nothing when another reconciliation is running', function () {
    reservationWithItem($this, $this->customer, $this->seats[0], 'expired');
    $lock = Cache::lock('reservations:reconcile', 60);
    $lock->get();

    $this->artisan('reservations:reconcile')->assertSuccessful();

    expect(StatsReconciliation::query()->count())->toBe(0)
        ->and(ReservationItem::query()->count())->toBe(1);

    $lock->release();
    reconcile();
    expect(ReservationItem::query()->count())->toBe(0);
});

it('does not change seat availability: an expired seat is available before and after the cleanup', function () {
    reservationWithItem($this, $this->customer, $this->seats[0], 'expired');
    $status = fn () => actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/seats?per_page=1")->json('data.0.status');

    expect($status())->toBe('available');
    reconcile();
    expect($status())->toBe('available');
});

it('schedules the reconciliation by the configured interval and the retention once a day', function () {
    $events = collect(app(Schedule::class)->events());
    $reconcile = $events->first(fn ($e) => str_contains($e->command, 'reservations:reconcile'));
    $purge = $events->first(fn ($e) => str_contains($e->command, 'tickets:purge-past-events'));

    expect($reconcile)->not->toBeNull()
        ->and($reconcile->expression)->toBe('*/5 * * * *')
        ->and($reconcile->withoutOverlapping)->toBeTrue()
        ->and($reconcile->onOneServer)->toBeTrue()
        ->and($purge)->not->toBeNull()
        ->and($purge->expression)->toBe('0 3 * * *');
});
