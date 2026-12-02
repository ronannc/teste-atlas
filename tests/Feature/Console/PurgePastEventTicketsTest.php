<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ticket\PurgePastEventTicketsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
});

function purchaseFor(object $test, Event $event, int $number): Ticket
{
    $sector = Sector::factory()->for($event)->create(['name' => "S{$number}"]);
    $seat = Seat::factory()->create(['event_id' => $event->id, 'sector_id' => $sector->id, 'number' => $number]);
    $reservation = Reservation::factory()->confirmed()->state(['user_id' => $test->customer->id, 'event_id' => $event->id])->create();
    ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id]);

    return Ticket::factory()->withCpf()->create([
        'reservation_id' => $reservation->id, 'event_id' => $event->id, 'seat_id' => $seat->id, 'user_id' => $test->customer->id,
    ]);
}

it('deletes the tickets of past events, with their CPF copy, and keeps the confirmed reservation', function () {
    $past = Event::factory()->ownedBy($this->organizer)->past()->create();
    $future = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $old = purchaseFor($this, $past, 1);
    $kept = purchaseFor($this, $future, 2);

    $this->artisan('tickets:purge-past-events')->assertSuccessful();

    expect(Ticket::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(Reservation::query()->whereKey($old->reservation_id)->value('confirmed_at'))->not->toBeNull()
        ->and(ReservationItem::query()->where('seat_id', $old->seat_id)->exists())->toBeTrue();
});

it('does nothing when there is no ticket of a past event', function () {
    $future = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    purchaseFor($this, $future, 1);

    $this->artisan('tickets:purge-past-events')->assertSuccessful();

    expect(Ticket::query()->count())->toBe(1);
});

it('purges in more than one batch, up to the last ticket', function () {
    $past = Event::factory()->ownedBy($this->organizer)->past()->create();
    $sector = Sector::factory()->for($past)->create();
    $reservation = Reservation::factory()->confirmed()->state(['user_id' => $this->customer->id, 'event_id' => $past->id])->create();

    // 1.001 ingressos: o lote é de 1.000, então o último só some na segunda volta.
    DB::table('seats')->insert(array_map(
        fn (int $n) => ['event_id' => $past->id, 'sector_id' => $sector->id, 'row_label' => 'A', 'number' => $n],
        range(1, 1001),
    ));
    DB::table('tickets')->insert(DB::table('seats')->where('event_id', $past->id)->pluck('id')->map(fn ($seatId) => [
        'reservation_id' => $reservation->id, 'event_id' => $past->id, 'seat_id' => $seatId,
        'user_id' => $this->customer->id, 'price_cents' => 1, 'code' => Ticket::newCode(), 'created_at' => now(),
    ])->all());

    expect(Ticket::query()->count())->toBe(1001)
        ->and(app(PurgePastEventTicketsService::class)->execute())->toBe(1001)
        ->and(Ticket::query()->count())->toBe(0);
});
