<?php

use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
});

it('refuses to remove an organizer who still has an open event', function () {
    Event::factory()->ownedBy($this->organizer)->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Este organizador tem eventos em aberto e não pode ser removido.');

    expect(User::find($this->organizer->id))->not->toBeNull()
        ->and($this->organizer->fresh()->email)->not->toContain('anonimizado');
});

it('also refuses when the open event already has its sale open', function () {
    Event::factory()->ownedBy($this->organizer)->salesOpen()->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertUnprocessable();
});

it('allows removing an organizer whose events already happened and keeps those events', function () {
    $past = Event::factory()->ownedBy($this->organizer)->past()->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();

    expect(User::find($this->organizer->id))->toBeNull()
        ->and(Event::find($past->id))->not->toBeNull()
        ->and(Event::find($past->id)->organizer_id)->toBe($this->organizer->id);
});

it('only another organizer events do not block', function () {
    $other = User::factory()->organizer()->create();
    Event::factory()->ownedBy($other)->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();
});
