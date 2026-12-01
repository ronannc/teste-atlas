<?php

use App\Models\Event;
use App\Models\User;
use App\Services\Event\StoreEventService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
});

function eventPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Show de Rock',
        'description' => 'Uma noite inesquecível.',
        'venue' => 'Arena Central',
        'starts_at' => now()->addDays(30)->toIso8601String(),
        'sales_open_at' => now()->addDays(10)->toIso8601String(),
    ], $overrides);
}

it('lets an organizer create an event for himself, ignoring any organizer_id sent', function () {
    $other = User::factory()->organizer()->create();

    $response = actingWithToken($this->organizer)
        ->postJson('/api/v1/events', eventPayload(['organizer_id' => $other->id]));

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Show de Rock')
        ->assertJsonPath('data.organizer_id', $this->organizer->id)
        ->assertJsonPath('data.sales_status', 'upcoming');

    expect(Event::first()->organizer_id)->toBe($this->organizer->id);
});

it('has no per-event reservation ttl: the field is ignored and never returned', function () {
    actingWithToken($this->organizer)
        ->postJson('/api/v1/events', eventPayload(['reservation_ttl_minutes' => 30]))
        ->assertCreated()
        ->assertJsonMissingPath('data.reservation_ttl_minutes');

    expect(Event::first()->getAttributes())->not->toHaveKey('reservation_ttl_minutes');
});

it('requires the admin to inform a valid organizer', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($this->admin)->postJson('/api/v1/events', eventPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('organizer_id');

    actingWithToken($this->admin)->postJson('/api/v1/events', eventPayload(['organizer_id' => $customer->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('organizer_id');

    actingWithToken($this->admin)->postJson('/api/v1/events', eventPayload(['organizer_id' => 999999]))
        ->assertUnprocessable()->assertJsonValidationErrors('organizer_id');

    actingWithToken($this->admin)->postJson('/api/v1/events', eventPayload(['organizer_id' => $this->organizer->id]))
        ->assertCreated()
        ->assertJsonPath('data.organizer_id', $this->organizer->id);
});

it('forbids customers, and authorizes before validating', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($customer)->postJson('/api/v1/events', eventPayload())->assertForbidden();
    actingWithToken($customer)->postJson('/api/v1/events', [])->assertForbidden();
});

it('rejects invalid data', function (array $overrides, string $field) {
    actingWithToken($this->organizer)
        ->postJson('/api/v1/events', eventPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'missing venue' => [['venue' => ''], 'venue'],
    'missing starts_at' => [['starts_at' => null], 'starts_at'],
    'starts_at in the past' => [['starts_at' => '2020-01-01T10:00:00Z'], 'starts_at'],
    'invalid starts_at' => [['starts_at' => 'amanhã'], 'starts_at'],
    'missing sales_open_at' => [['sales_open_at' => null], 'sales_open_at'],
    'sales opens after the event starts' => [['sales_open_at' => now()->addDays(40)->toIso8601String()], 'sales_open_at'],
    'description too long' => [['description' => str_repeat('a', 5001)], 'description'],
]);

it('rejects a sales opening equal to the event start', function () {
    $start = now()->addDays(30)->toIso8601String();

    actingWithToken($this->organizer)
        ->postJson('/api/v1/events', eventPayload(['starts_at' => $start, 'sales_open_at' => $start]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sales_open_at');
});

it('accepts a sales opening in the past', function () {
    actingWithToken($this->organizer)
        ->postJson('/api/v1/events', eventPayload(['sales_open_at' => now()->subDay()->toIso8601String()]))
        ->assertCreated()
        ->assertJsonPath('data.sales_status', 'open');
});

it('stores dates in UTC whatever the offset sent', function () {
    $response = actingWithToken($this->organizer)->postJson('/api/v1/events', eventPayload([
        'starts_at' => '2027-06-10T20:00:00-03:00',
        'sales_open_at' => '2027-05-01T09:00:00-03:00',
    ]));

    $response->assertCreated()
        ->assertJsonPath('data.starts_at', '2027-06-10T23:00:00.000000Z')
        ->assertJsonPath('data.sales_open_at', '2027-05-01T12:00:00.000000Z');

    $row = DB::table('events')->first();

    expect($row->starts_at)->toBe('2027-06-10 23:00:00')
        ->and($row->sales_open_at)->toBe('2027-05-01 12:00:00');
});

it('enforces "the sale opens before the event starts" in the service', function () {
    $data = [
        'name' => 'Show', 'venue' => 'Arena',
        'starts_at' => now()->addDay()->toIso8601String(),
        'sales_open_at' => now()->addDays(2)->toIso8601String(),
    ];

    expect(fn () => app(StoreEventService::class)->execute($data, $this->organizer))
        ->toThrow(ValidationException::class, 'A abertura da venda deve ser anterior ao início do evento.');

    expect(Event::count())->toBe(0);
});

it('keeps that rule out of the database: the events table has no CHECK constraint', function () {
    $checks = DB::table('information_schema.table_constraints')
        ->where('table_schema', DB::connection()->getDatabaseName())
        ->where('table_name', 'events')
        ->where('constraint_type', 'CHECK')
        ->count();

    expect($checks)->toBe(0);
});
