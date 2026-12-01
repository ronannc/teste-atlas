<?php

use App\Models\Event;
use App\Models\User;
use App\Services\Event\UpdateEventService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->create(['name' => 'Original']);
});

it('lets the owner and the admin edit an event whose sale has not opened', function () {
    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$this->event->id}", [
            'name' => 'Novo Nome',
            'venue' => 'Novo Local',
            'starts_at' => now()->addDays(60)->toIso8601String(),
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Novo Nome')
        ->assertJsonPath('data.venue', 'Novo Local');

    actingWithToken($this->admin)
        ->patchJson("/api/v1/events/{$this->event->id}", ['description' => 'Editada pelo admin'])
        ->assertOk()
        ->assertJsonPath('data.description', 'Editada pelo admin');
});

it('keeps the owner when the client sends an organizer_id', function () {
    $other = User::factory()->organizer()->create();

    actingWithToken($this->admin)
        ->patchJson("/api/v1/events/{$this->event->id}", ['name' => 'X', 'organizer_id' => $other->id])
        ->assertOk();

    expect($this->event->fresh()->organizer_id)->toBe($this->organizer->id);
});

it('requires at least one field', function () {
    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$this->event->id}", [])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('keeps starts_at and sales_open_at consistent', function () {
    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$this->event->id}", ['sales_open_at' => now()->addDays(40)->toIso8601String()])
        ->assertUnprocessable()->assertJsonValidationErrors('sales_open_at');

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$this->event->id}", ['starts_at' => now()->addDays(5)->toIso8601String()])
        ->assertUnprocessable()->assertJsonValidationErrors('sales_open_at');

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$this->event->id}", [
            'starts_at' => now()->addDays(50)->toIso8601String(),
            'sales_open_at' => now()->addDays(20)->toIso8601String(),
        ])
        ->assertOk();
});

it('rejects moving the start to the past', function () {
    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$this->event->id}", ['starts_at' => now()->subDay()->toIso8601String()])
        ->assertUnprocessable();
});

it('rejects invalid values', function (array $payload, string $field) {
    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$this->event->id}", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'empty name' => [['name' => ''], 'name'],
    'invalid date' => [['starts_at' => 'xx'], 'starts_at'],
]);

it('locks starts_at and sales_open_at once the sale has opened', function (string $field) {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();

    $payload = match ($field) {
        'starts_at' => ['starts_at' => now()->addDays(90)->toIso8601String()],
        'sales_open_at' => ['sales_open_at' => now()->subDays(3)->toIso8601String()],
    };

    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$event->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A venda deste evento já abriu: só o nome, a descrição e o local podem ser alterados.');

    $fresh = $event->fresh();

    expect($fresh->starts_at->equalTo($event->starts_at->startOfSecond()))->toBeTrue();
})->with(['starts_at', 'sales_open_at']);

it('still lets name, description and venue change once the sale has opened', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$event->id}", ['name' => 'Renomeado', 'description' => 'Nova', 'venue' => 'Outro lugar'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Renomeado')
        ->assertJsonPath('data.venue', 'Outro lugar');
});

it('does not count a resent unchanged value as a change, even in another timezone', function () {
    $event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    $event = $event->fresh();

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/events/{$event->id}", [
            'name' => 'Mesmo evento',
            'starts_at' => $event->starts_at->copy()->setTimezone('America/Sao_Paulo')->toIso8601String(),
            'sales_open_at' => $event->sales_open_at->toIso8601String(),
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Mesmo evento');
});

it('forbids customers and other organizers', function () {
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($other)->patchJson("/api/v1/events/{$this->event->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($customer)->patchJson("/api/v1/events/{$this->event->id}", ['name' => 'X'])->assertForbidden();

    expect($this->event->fresh()->name)->toBe('Original');
});

it('judges "has the sale opened?" by the stored event, not by the dates sent in the same request', function () {
    // A venda ainda não abriu. Mover a abertura para o passado e o início para depois, na MESMA
    // requisição, é permitido: só uma venda que já estava aberta trava as datas.
    $payload = [
        'sales_open_at' => now()->subHour()->toIso8601String(),
        'starts_at' => now()->addDays(50)->toIso8601String(),
    ];

    actingWithToken($this->organizer)->patchJson("/api/v1/events/{$this->event->id}", $payload)
        ->assertOk()
        ->assertJsonPath('data.sales_status', 'open');
});

it('enforces the dates rule in the service against the final state, saving nothing on failure', function () {
    $before = $this->event->fresh();

    // O início já gravado é mantido; só a abertura da venda tenta passar dele.
    expect(fn () => app(UpdateEventService::class)->execute($this->event, [
        'name' => 'Não deve ser salvo',
        'sales_open_at' => $before->starts_at->copy()->addDay()->toIso8601String(),
    ]))->toThrow(ValidationException::class, 'A abertura da venda deve ser anterior ao início do evento.');

    $after = $this->event->fresh();

    expect($after->name)->toBe($before->name)
        ->and($after->sales_open_at->equalTo($before->sales_open_at))->toBeTrue();
});
