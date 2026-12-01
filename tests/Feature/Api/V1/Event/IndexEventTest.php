<?php

use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->orgA = User::factory()->organizer()->create();
    $this->orgB = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
});

it('scopes the list by role: admin and customer see everything, an organizer only his own', function () {
    Event::factory()->ownedBy($this->orgA)->count(2)->create();
    Event::factory()->ownedBy($this->orgB)->count(3)->create();

    expect(actingWithToken($this->admin)->getJson('/api/v1/events')->json('meta.total'))->toBe(5)
        ->and(actingWithToken($this->customer)->getJson('/api/v1/events')->json('meta.total'))->toBe(5)
        ->and(actingWithToken($this->orgA)->getJson('/api/v1/events')->json('meta.total'))->toBe(2)
        ->and(actingWithToken($this->orgB)->getJson('/api/v1/events')->json('meta.total'))->toBe(3);
});

it('applies no date filter by default: the customer sees events that already happened too', function () {
    $future = Event::factory()->ownedBy($this->orgA)->create(['name' => 'Futuro']);
    $past = Event::factory()->ownedBy($this->orgA)->past()->create(['name' => 'Passado']);

    $names = actingWithToken($this->customer)->getJson('/api/v1/events')->json('data.*.name');

    expect($names)->toContain('Futuro', 'Passado');
});

it('shows the owner id only to the admin and to the owner', function () {
    Event::factory()->ownedBy($this->orgA)->create();

    expect(actingWithToken($this->admin)->getJson('/api/v1/events')->json('data.0'))->toHaveKey('organizer_id')
        ->and(actingWithToken($this->orgA)->getJson('/api/v1/events')->json('data.0'))->toHaveKey('organizer_id')
        ->and(actingWithToken($this->customer)->getJson('/api/v1/events')->json('data.0'))->not->toHaveKey('organizer_id');
});

it('paginates with 15 per page by default, accepts per_page and caps it at 100', function () {
    Event::factory()->ownedBy($this->orgA)->count(20)->create();

    actingWithToken($this->admin)->getJson('/api/v1/events')->assertOk()->assertJsonCount(15, 'data');
    actingWithToken($this->admin)->getJson('/api/v1/events?per_page=4&page=2')->assertOk()
        ->assertJsonCount(4, 'data')->assertJsonPath('meta.current_page', 2);
    actingWithToken($this->admin)->getJson('/api/v1/events?per_page=101')
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('searches by name or venue, escaping LIKE wildcards', function () {
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'Rock in Rio', 'venue' => 'Cidade do Rock']);
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'Peça Teatral', 'venue' => 'Teatro Municipal']);

    $byName = actingWithToken($this->customer)->getJson('/api/v1/events?search=rock')->json('data.*.name');
    $byVenue = actingWithToken($this->customer)->getJson('/api/v1/events?search=municipal')->json('data.*.name');
    $wildcard = actingWithToken($this->customer)->getJson('/api/v1/events?search=%25')->json('data');

    expect($byName)->toBe(['Rock in Rio'])
        ->and($byVenue)->toBe(['Peça Teatral'])
        ->and($wildcard)->toBeEmpty();
});

it('filters by an optional date range on starts_at', function () {
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'Janeiro', 'starts_at' => '2027-01-15 20:00:00', 'sales_open_at' => '2026-12-20 10:00:00']);
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'Março', 'starts_at' => '2027-03-10 20:00:00', 'sales_open_at' => '2026-12-20 10:00:00']);

    $from = actingWithToken($this->customer)->getJson('/api/v1/events?starts_from=2027-02-01')->json('data.*.name');
    $to = actingWithToken($this->customer)->getJson('/api/v1/events?starts_to=2027-01-31')->json('data.*.name');
    $both = actingWithToken($this->customer)->getJson('/api/v1/events?starts_from=2027-01-15&starts_to=2027-01-15')->json('data.*.name');

    expect($from)->toBe(['Março'])->and($to)->toBe(['Janeiro'])->and($both)->toBe(['Janeiro']);

    actingWithToken($this->customer)->getJson('/api/v1/events?starts_from=2027-03-01&starts_to=2027-01-01')
        ->assertUnprocessable()->assertJsonValidationErrors('starts_to');
});

it('filters by organizer_id only for the admin', function () {
    Event::factory()->ownedBy($this->orgA)->count(2)->create();
    Event::factory()->ownedBy($this->orgB)->count(3)->create();

    expect(actingWithToken($this->admin)->getJson("/api/v1/events?organizer_id={$this->orgB->id}")->json('meta.total'))->toBe(3)
        // Um organizador não consegue espiar os eventos de outro: o filtro é ignorado e o escopo vale.
        ->and(actingWithToken($this->orgA)->getJson("/api/v1/events?organizer_id={$this->orgB->id}")->json('meta.total'))->toBe(2);
});

it('sorts by starts_at ascending by default and accepts sort and direction', function () {
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'B', 'starts_at' => now()->addDays(20), 'sales_open_at' => now()->addDay()]);
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'C', 'starts_at' => now()->addDays(10), 'sales_open_at' => now()->addDay()]);
    Event::factory()->ownedBy($this->orgA)->create(['name' => 'A', 'starts_at' => now()->addDays(30), 'sales_open_at' => now()->addDay()]);

    $byDate = actingWithToken($this->customer)->getJson('/api/v1/events')->json('data.*.name');
    $byNameDesc = actingWithToken($this->customer)->getJson('/api/v1/events?sort=name&direction=desc')->json('data.*.name');

    expect($byDate)->toBe(['C', 'B', 'A'])->and($byNameDesc)->toBe(['C', 'B', 'A']);

    actingWithToken($this->customer)->getJson('/api/v1/events?sort=organizer_id')
        ->assertUnprocessable()->assertJsonValidationErrors('sort');
});
