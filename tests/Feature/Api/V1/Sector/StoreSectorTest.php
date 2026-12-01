<?php

use App\Models\Event;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use App\Services\Sector\GenerateSeatsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
});

function sectorPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Pista',
        'price_cents' => 15000,
        'rows' => 3,
        'seats_per_row' => 4,
    ], $overrides);
}

it('creates the sector and generates its seats A-1 to C-4', function () {
    $response = actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload());

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Pista')
        ->assertJsonPath('data.price_cents', 15000)
        ->assertJsonPath('data.rows', 3)
        ->assertJsonPath('data.seats_per_row', 4)
        ->assertJsonPath('data.seats_count', 12)
        ->assertJsonPath('data.event_id', $this->event->id);

    $labels = Seat::query()->orderBy('id')->get()->map->label()->all();

    expect($labels)->toHaveCount(12)
        ->and($labels[0])->toBe('A-1')
        ->and($labels[3])->toBe('A-4')
        ->and($labels[4])->toBe('B-1')
        ->and($labels[11])->toBe('C-4')
        ->and(Seat::where('event_id', $this->event->id)->count())->toBe(12);
});

it('names rows like a spreadsheet past Z: AA, AB...', function () {
    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload(['rows' => 30, 'seats_per_row' => 1]))
        ->assertCreated();

    $rows = Seat::query()->pluck('row_label');

    expect($rows)->toHaveCount(30)
        ->and($rows->unique())->toHaveCount(30)
        ->and($rows->contains('Z'))->toBeTrue()
        ->and($rows->contains('AA'))->toBeTrue()
        ->and($rows->contains('AD'))->toBeTrue();
});

it('generates the maximum size of 100 x 100 = 10,000 seats', function () {
    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload(['rows' => 100, 'seats_per_row' => 100]))
        ->assertCreated()
        ->assertJsonPath('data.seats_count', 10000);

    expect(Seat::count())->toBe(10000)
        ->and(Seat::distinct()->count('row_label'))->toBe(100);
});

it('lets the admin manage any event map', function () {
    actingWithToken($this->admin)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())
        ->assertCreated();
});

it('accepts a free sector (price 0) and the same name in another event', function () {
    $other = Event::factory()->ownedBy($this->organizer)->create();

    actingWithToken($this->organizer)->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload(['price_cents' => 0]))->assertCreated();
    actingWithToken($this->organizer)->postJson("/api/v1/events/{$other->id}/sectors", sectorPayload())->assertCreated();
});

it('rejects invalid data', function (array $overrides, string $field) {
    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Sector::count())->toBe(0)->and(Seat::count())->toBe(0);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'name too long' => [['name' => str_repeat('a', 101)], 'name'],
    'rows zero' => [['rows' => 0], 'rows'],
    'rows above 100' => [['rows' => 101], 'rows'],
    'rows missing' => [['rows' => null], 'rows'],
    'seats per row zero' => [['seats_per_row' => 0], 'seats_per_row'],
    'seats per row above 100' => [['seats_per_row' => 101], 'seats_per_row'],
    'negative price' => [['price_cents' => -1], 'price_cents'],
    'price above the cap' => [['price_cents' => 10_000_001], 'price_cents'],
    'fractional price' => [['price_cents' => '10.5'], 'price_cents'],
    'missing price' => [['price_cents' => null], 'price_cents'],
]);

it('rejects a duplicated sector name inside the same event', function () {
    Sector::factory()->for($this->event)->create(['name' => 'Pista']);

    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('closes the map once the sale has opened', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();

    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$event->id}/sectors", sectorPayload())
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A venda deste evento já abriu: o mapa de assentos não pode mais ser alterado.');

    expect(Sector::count())->toBe(0);
});

it('forbids customers and other organizers, authorizing before validating', function () {
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($other)->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())->assertForbidden();
    actingWithToken($customer)->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())->assertForbidden();
    actingWithToken($customer)->postJson("/api/v1/events/{$this->event->id}/sectors", [])->assertForbidden();

    expect(Sector::count())->toBe(0);
});

it('requires authentication and an existing event', function () {
    $this->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())->assertUnauthorized();

    actingWithToken($this->organizer)->postJson('/api/v1/events/999999/sectors', sectorPayload())->assertNotFound();
});

it('never leaves a half-built sector when seat generation fails', function () {
    $this->mock(GenerateSeatsService::class)
        ->shouldReceive('execute')
        ->andThrow(new RuntimeException('falha no meio da geração'));

    $this->withoutExceptionHandling();

    expect(fn () => actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload()))
        ->toThrow(RuntimeException::class);

    expect(Sector::count())->toBe(0)->and(Seat::count())->toBe(0);
});

it('answers 422, not 500, when two requests race on the same name', function () {
    // Simula a corrida: a validação passa (nome livre) mas o banco recusa porque outro request já criou.
    $this->mock(GenerateSeatsService::class)
        ->shouldReceive('execute')
        ->andReturnUsing(function () {
            throw new UniqueConstraintViolationException('mysql', 'insert', [], new Exception('duplicate'));
        });

    actingWithToken($this->organizer)
        ->postJson("/api/v1/events/{$this->event->id}/sectors", sectorPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect(Sector::count())->toBe(0);
});
