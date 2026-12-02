<?php

use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->customer = User::factory()->customer()->create();
    $this->event = Event::factory()->create();
    $this->sector = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'A', 'price_cents' => 10000, 'rows_count' => 5, 'seats_per_row' => 10]);
    $this->travelTo(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
});

function reserveSoldOn(object $test, int $count, ?string $confirmedAt): Reservation
{
    $seats = Seat::query()->where('sector_id', $test->sector->id)->whereNotIn('id', ReservationItem::query()->select('seat_id'))->orderBy('id')->limit($count)->get();

    $reservation = Reservation::factory()->create([
        'user_id' => $test->customer->id, 'event_id' => $test->event->id, 'seat_count' => $count, 'total_cents' => $count * 10000,
        'confirmed_at' => $confirmedAt,
    ]);

    foreach ($seats as $seat) {
        ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id, 'price_cents' => 10000]);
    }

    return $reservation;
}

/** O que o sistema faz ao cancelar: grava `cancelled_at` (o `updated_at` acompanha) e apaga os itens. */
function cancelSoldPurchase(Reservation $reservation): void
{
    $reservation->forceFill(['cancelled_at' => now()])->save();
    ReservationItem::query()->where('reservation_id', $reservation->id)->delete();
}

/** @return array<string, object> */
function salesDailyRows(Event $event): array
{
    return DB::table('event_sales_daily')->where('event_id', $event->id)->orderBy('date')->get()->keyBy('date')->all();
}

it('builds the whole history on the first reconcile', function () {
    reserveSoldOn($this, 2, '2026-12-01 10:00:00');
    reserveSoldOn($this, 3, '2026-12-02 10:00:00');

    $this->artisan('reservations:reconcile')->assertSuccessful();

    $rows = salesDailyRows($this->event);

    expect(array_keys($rows))->toBe(['2026-12-01', '2026-12-02'])
        ->and($rows['2026-12-01']->tickets_sold)->toBe(2)
        ->and($rows['2026-12-02']->gross_cents)->toBe(30000)
        ->and(DB::table('event_sector_sales_daily')->where('event_id', $this->event->id)->sum('tickets_sold'))->toEqual(5);
});

it('ignores pending and expired reservations', function () {
    reserveSoldOn($this, 1, null);
    Reservation::factory()->expired()->create(['user_id' => $this->customer->id, 'event_id' => $this->event->id]);

    $this->artisan('reservations:reconcile')->assertSuccessful();

    expect(salesDailyRows($this->event))->toBe([]);
});

it('recalculates only the days that changed', function () {
    reserveSoldOn($this, 2, '2026-12-01 10:00:00');
    $purchase = reserveSoldOn($this, 3, '2026-12-02 10:00:00');

    // A conciliação relê desde a execução anterior menos 1 minuto de folga: deixa passar o tempo antes de rodar.
    $this->travel(10)->minutes();
    $this->artisan('reservations:reconcile')->assertSuccessful();

    $dayOneStamp = salesDailyRows($this->event)['2026-12-01']->updated_at;

    // Mais dez minutos e a compra do dia 2 é cancelada (hoje é dia 3).
    $this->travel(10)->minutes();
    cancelSoldPurchase($purchase);
    $this->artisan('reservations:reconcile')->assertSuccessful();

    $rows = salesDailyRows($this->event);

    // O dia 2 perdeu a venda, o dia 3 ganhou o cancelamento e o dia 1 nem foi recalculado.
    expect(array_keys($rows))->toBe(['2026-12-01', '2026-12-03'])
        ->and($rows['2026-12-01']->updated_at)->toBe($dayOneStamp)
        ->and($rows['2026-12-03']->tickets_sold)->toBe(0)
        ->and($rows['2026-12-03']->cancelled_reservations)->toBe(1)
        ->and($rows['2026-12-03']->cancelled_tickets)->toBe(3)
        ->and($rows['2026-12-03']->cancelled_cents)->toBe(30000);
});

it('is idempotent', function () {
    reserveSoldOn($this, 2, '2026-12-01 10:00:00');

    $this->artisan('reservations:reconcile')->assertSuccessful();
    $first = DB::table('event_sector_sales_daily')->where('event_id', $this->event->id)->get()->all();

    $this->travel(10)->minutes();
    $this->artisan('reservations:reconcile')->assertSuccessful();

    expect(DB::table('event_sector_sales_daily')->where('event_id', $this->event->id)->get()->all())->toEqual($first)
        ->and(salesDailyRows($this->event))->toHaveCount(1);
});

it('rebuilds the summary from the reservations, repairing any drift', function () {
    reserveSoldOn($this, 2, '2026-12-01 10:00:00');
    reserveSoldOn($this, 1, '2026-12-02 10:00:00');
    $this->artisan('reservations:reconcile')->assertSuccessful();
    $expected = salesDailyRows($this->event);

    DB::table('event_sales_daily')->where('event_id', $this->event->id)->update(['tickets_sold' => 999]);
    DB::table('event_sector_sales_daily')->where('event_id', $this->event->id)->delete();

    $this->artisan('sales:rebuild', ['--event' => $this->event->id])->expectsOutputToContain('1 evento(s) reconstruído(s)')->assertSuccessful();

    $rebuilt = salesDailyRows($this->event);

    expect($rebuilt['2026-12-01']->tickets_sold)->toBe($expected['2026-12-01']->tickets_sold)
        ->and($rebuilt['2026-12-02']->tickets_sold)->toBe(1)
        ->and(DB::table('event_sector_sales_daily')->where('event_id', $this->event->id)->sum('tickets_sold'))->toEqual(3);
});

it('rebuilds a history longer than one window and every event when none is given', function () {
    reserveSoldOn($this, 1, '2026-09-01 10:00:00');
    reserveSoldOn($this, 1, '2026-12-02 10:00:00');
    $other = Event::factory()->create();
    Reservation::factory()->confirmed()->create(['user_id' => $this->customer->id, 'event_id' => $other->id, 'confirmed_at' => '2026-11-01 10:00:00']);

    $this->artisan('sales:rebuild')->expectsOutputToContain('2 evento(s) reconstruído(s)')->assertSuccessful();

    expect(array_keys(salesDailyRows($this->event)))->toBe(['2026-09-01', '2026-12-02'])
        ->and(array_keys(salesDailyRows($other)))->toBe(['2026-11-01']);
});
