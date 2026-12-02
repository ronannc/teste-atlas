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
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
    $this->sectorA = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'A', 'price_cents' => 10000, 'rows_count' => 2, 'seats_per_row' => 5]);
    $this->sectorB = Sector::factory()->for($this->event)->withSeats()->create(['name' => 'B', 'price_cents' => 5000, 'rows_count' => 2, 'seats_per_row' => 5]);
    $this->travelTo(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
});

/**
 * Cria a reserva já com a data de confirmação (e de cancelamento) pedida, como o sistema deixa: a confirmada tem
 * os itens, a cancelada perdeu os itens e mantém o cabeçalho.
 */
function sellSeats(object $test, Sector $sector, int $count, ?string $confirmedAt, ?string $cancelledAt = null, bool $expired = false): Reservation
{
    $seats = Seat::query()->where('sector_id', $sector->id)->whereNotIn('id', ReservationItem::query()->select('seat_id'))->orderBy('id')->limit($count)->get();

    $reservation = Reservation::factory()->create([
        'user_id' => $test->customer->id,
        'event_id' => $test->event->id,
        'seat_count' => $count,
        'total_cents' => $count * $sector->price_cents,
        'expires_at' => $expired ? now()->subHour() : now()->addMinutes(10),
        'confirmed_at' => $confirmedAt,
        'cancelled_at' => $cancelledAt,
    ]);

    if ($cancelledAt === null) {
        foreach ($seats as $seat) {
            ReservationItem::factory()->create(['reservation_id' => $reservation->id, 'seat_id' => $seat->id, 'price_cents' => $sector->price_cents]);
        }
    }

    return $reservation;
}

/** O cenário de referência: duas vendas no dia 1, uma no dia 2, uma compra cancelada no dia 3, mais pendente e vencida. */
function referenceSales(object $test): void
{
    sellSeats($test, $test->sectorA, 2, '2026-12-01 10:00:00');
    sellSeats($test, $test->sectorB, 1, '2026-12-01 18:30:00');
    sellSeats($test, $test->sectorA, 3, '2026-12-02 09:00:00');
    // Confirmada no dia 2 e cancelada no dia 3: não é venda, e aparece como cancelada no dia 3.
    sellSeats($test, $test->sectorB, 2, '2026-12-02 11:00:00', '2026-12-03 08:00:00');
    // Pendente e vencida: nunca são venda.
    sellSeats($test, $test->sectorA, 1, null);
    sellSeats($test, $test->sectorB, 1, null, expired: true);

    test()->artisan('reservations:reconcile')->assertSuccessful();
}

function salesReport(object $test, string $query = ''): TestResponse
{
    return actingWithToken($test->organizer)->getJson("/api/v1/events/{$test->event->id}/sales-report{$query}");
}

it('requires authentication', function () {
    $this->getJson("/api/v1/events/{$this->event->id}/sales-report")->assertUnauthorized();
});

it('is only for the owner organizer and the admin', function () {
    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/sales-report")->assertForbidden();
    actingWithToken(User::factory()->organizer()->create())->getJson("/api/v1/events/{$this->event->id}/sales-report")->assertForbidden();
    actingWithToken($this->organizer)->getJson("/api/v1/events/{$this->event->id}/sales-report")->assertOk();
    actingWithToken(User::factory()->admin()->create())->getJson("/api/v1/events/{$this->event->id}/sales-report")->assertOk();
    actingWithToken($this->organizer)->getJson('/api/v1/events/999999/sales-report')->assertNotFound();
});

it('answers zeros for an event without sales, listing every sector', function () {
    salesReport($this)->assertOk()
        ->assertJsonPath('data.summary.tickets_sold', 0)
        ->assertJsonPath('data.summary.gross_cents', 0)
        ->assertJsonPath('data.summary.capacity', 20)
        ->assertJsonPath('data.calculated_at', null)
        ->assertJsonCount(2, 'data.by_sector')
        ->assertJsonPath('data.by_day', []);
});

it('reports only confirmed and not cancelled sales', function () {
    referenceSales($this);

    salesReport($this)->assertOk()
        ->assertJsonPath('data.summary', [
            'tickets_sold' => 6,
            'reservations_confirmed' => 3,
            'gross_cents' => 55000,
            'average_ticket_cents' => 9166,
            'capacity' => 20,
            'occupancy' => 0.3,
            'cancelled_reservations' => 1,
            'cancelled_tickets' => 2,
            'cancelled_cents' => 10000,
        ])
        ->assertJsonPath('data.by_sector.0.name', 'A')
        ->assertJsonPath('data.by_sector.0.tickets_sold', 5)
        ->assertJsonPath('data.by_sector.0.gross_cents', 50000)
        ->assertJsonPath('data.by_sector.0.capacity', 10)
        ->assertJsonPath('data.by_sector.0.occupancy', 0.5)
        ->assertJsonPath('data.by_sector.1.tickets_sold', 1)
        ->assertJsonPath('data.by_sector.1.gross_cents', 5000)
        // O dia 3 só tem cancelamento: não é dia de venda.
        ->assertJsonCount(2, 'data.by_day')
        ->assertJsonPath('data.by_day.0', ['date' => '2026-12-01', 'tickets_sold' => 3, 'reservations_confirmed' => 2, 'gross_cents' => 25000])
        ->assertJsonPath('data.by_day.1', ['date' => '2026-12-02', 'tickets_sold' => 3, 'reservations_confirmed' => 1, 'gross_cents' => 30000]);
});

it('filters sales and cancellations by day', function () {
    referenceSales($this);

    salesReport($this, '?from=2026-12-02&to=2026-12-02')->assertOk()
        ->assertJsonPath('data.summary.tickets_sold', 3)
        ->assertJsonPath('data.summary.gross_cents', 30000)
        ->assertJsonPath('data.summary.cancelled_reservations', 0)
        ->assertJsonPath('data.by_sector.0.tickets_sold', 3)
        ->assertJsonPath('data.by_sector.1.tickets_sold', 0)
        ->assertJsonCount(1, 'data.by_day');

    salesReport($this, '?from=2026-12-03')->assertOk()
        ->assertJsonPath('data.summary.tickets_sold', 0)
        ->assertJsonPath('data.summary.cancelled_reservations', 1)
        ->assertJsonPath('data.summary.cancelled_cents', 10000);
});

it('does not see other events sales', function () {
    referenceSales($this);
    $other = Event::factory()->ownedBy($this->organizer)->create();

    actingWithToken($this->organizer)->getJson("/api/v1/events/{$other->id}/sales-report")->assertOk()
        ->assertJsonPath('data.summary.tickets_sold', 0);
});

it('validates the date filters', function (string $query, string $field) {
    salesReport($this, $query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'formato inválido' => ['?from=01/12/2026', 'from'],
    'fim antes do início' => ['?from=2026-12-02&to=2026-12-01', 'to'],
    'intervalo grande demais' => ['?from=2025-01-01&to=2026-12-01', 'to'],
]);

it('accepts the maximum range', function () {
    salesReport($this, '?from=2025-12-01&to=2026-12-02')->assertOk();
});

it('matches the live aggregation of reservations and items', function () {
    referenceSales($this);

    $live = DB::table('reservation_items as item')
        ->join('reservations as rv', 'rv.id', '=', 'item.reservation_id')
        ->where('rv.event_id', $this->event->id)->whereNotNull('rv.confirmed_at')->whereNull('rv.cancelled_at')
        ->selectRaw('COUNT(*) as tickets, SUM(item.price_cents) as cents')->first();

    $data = salesReport($this)->json('data');

    expect($data['summary']['tickets_sold'])->toBe((int) $live->tickets)
        ->and($data['summary']['gross_cents'])->toBe((int) $live->cents)
        ->and(array_sum(array_column($data['by_sector'], 'gross_cents')))->toBe((int) $live->cents);
});
