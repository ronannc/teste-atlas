<?php

use App\Models\Event;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
    $this->sector = Sector::factory()->for($this->event)->withSeats()->create([
        'name' => 'Pista', 'price_cents' => 10000, 'rows_count' => 2, 'seats_per_row' => 3,
    ]);
    $this->url = "/api/v1/events/{$this->event->id}/sectors/{$this->sector->id}";
});

it('changes name and price for the owner and for the admin', function () {
    actingWithToken($this->organizer)->patchJson($this->url, ['name' => 'Pista Premium', 'price_cents' => 25000])
        ->assertOk()
        ->assertJsonPath('data.name', 'Pista Premium')
        ->assertJsonPath('data.price_cents', 25000);

    actingWithToken($this->admin)->patchJson($this->url, ['price_cents' => 0])
        ->assertOk()
        ->assertJsonPath('data.price_cents', 0);
});

it('ignores rows and seats_per_row: the geometry is immutable', function () {
    actingWithToken($this->organizer)->patchJson($this->url, ['name' => 'Pista', 'rows' => 50, 'seats_per_row' => 50])
        ->assertOk()
        ->assertJsonPath('data.rows', 2)
        ->assertJsonPath('data.seats_per_row', 3)
        ->assertJsonPath('data.seats_count', 6);

    expect(Seat::count())->toBe(6);
});

it('keeps the name unique inside the event, accepting the sector own name', function () {
    Sector::factory()->for($this->event)->create(['name' => 'Camarote']);

    actingWithToken($this->organizer)->patchJson($this->url, ['name' => 'Pista'])->assertOk();

    actingWithToken($this->organizer)->patchJson($this->url, ['name' => 'Camarote'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('rejects invalid values and an empty body', function (array $payload, string $field) {
    actingWithToken($this->organizer)->patchJson($this->url, $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'empty body' => [[], 'name'],
    'empty name' => [['name' => ''], 'name'],
    'negative price' => [['price_cents' => -5], 'price_cents'],
    'price above the cap' => [['price_cents' => 10_000_001], 'price_cents'],
]);

it('closes the map once the sale has opened', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $sector = Sector::factory()->for($event)->create(['name' => 'Fixo', 'price_cents' => 500]);

    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$event->id}/sectors/{$sector->id}", ['price_cents' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A venda deste evento já abriu: o mapa de assentos não pode mais ser alterado.');

    expect($sector->fresh()->price_cents)->toBe(500);
});

it('forbids customers and other organizers', function () {
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($other)->patchJson($this->url, ['name' => 'X'])->assertForbidden();
    actingWithToken($customer)->patchJson($this->url, ['name' => 'X'])->assertForbidden();

    expect($this->sector->fresh()->name)->toBe('Pista');
});
