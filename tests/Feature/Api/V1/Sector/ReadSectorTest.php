<?php

use App\Models\Event;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create();
    $this->sector = Sector::factory()->for($this->event)->create(['name' => 'Camarote', 'price_cents' => 30000]);
});

it('lets whoever can see the event see its sectors', function () {
    foreach ([$this->admin, $this->organizer, $this->customer] as $viewer) {
        actingWithToken($viewer)->getJson("/api/v1/events/{$this->event->id}/sectors")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Camarote')
            ->assertJsonPath('data.0.price_cents', 30000);

        actingWithToken($viewer)->getJson("/api/v1/events/{$this->event->id}/sectors/{$this->sector->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $this->sector->id)
            ->assertJsonPath('data.seats_count', 6);
    }
});

it('forbids an organizer who does not own the event', function () {
    $other = User::factory()->organizer()->create();

    actingWithToken($other)->getJson("/api/v1/events/{$this->event->id}/sectors")->assertForbidden();
    actingWithToken($other)->getJson("/api/v1/events/{$this->event->id}/sectors/{$this->sector->id}")->assertForbidden();
});

it('answers 404 when the sector belongs to another event', function () {
    $otherEvent = Event::factory()->ownedBy($this->organizer)->create();
    $foreign = Sector::factory()->for($otherEvent)->create();

    actingWithToken($this->organizer)->getJson("/api/v1/events/{$this->event->id}/sectors/{$foreign->id}")->assertNotFound();
    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$this->event->id}/sectors/{$foreign->id}", ['name' => 'X'])->assertNotFound();
    actingWithToken($this->organizer)->deleteJson("/api/v1/events/{$this->event->id}/sectors/{$foreign->id}")->assertNotFound();

    expect($foreign->fresh())->not->toBeNull();
});

it('lists only the sectors of that event, paginated and sortable', function () {
    Sector::factory()->for($this->event)->create(['name' => 'Arquibancada', 'price_cents' => 1000]);
    Sector::factory()->for(Event::factory()->ownedBy($this->organizer))->create(['name' => 'De outro evento']);

    $byName = actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/sectors")->json('data.*.name');
    $byPriceDesc = actingWithToken($this->customer)
        ->getJson("/api/v1/events/{$this->event->id}/sectors?sort=price_cents&direction=desc")->json('data.*.name');

    expect($byName)->toBe(['Arquibancada', 'Camarote'])
        ->and($byPriceDesc)->toBe(['Camarote', 'Arquibancada']);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/sectors?per_page=1")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);

    actingWithToken($this->customer)->getJson("/api/v1/events/{$this->event->id}/sectors?per_page=101")
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('requires authentication', function () {
    $this->getJson("/api/v1/events/{$this->event->id}/sectors")->assertUnauthorized();
});
