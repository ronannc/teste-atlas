<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create([
        'email' => 'ana@show.test',
        'password' => 'senha-atual-1',
    ]);
});

it('lets the admin edit any organizer without the current password', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['name' => 'Novo Nome', 'password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Novo Nome');

    expect(Hash::check('nova-senha-1', $this->organizer->fresh()->password))->toBeTrue();
});

it('lets an organizer edit his own name and email', function () {
    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['name' => 'Ana Editada', 'email' => 'NOVA@show.test'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ana Editada')
        ->assertJsonPath('data.email', 'nova@show.test');
});

it('accepts his own email unchanged, but rejects another account email', function () {
    User::factory()->create(['email' => 'outro@show.test']);

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['email' => 'ana@show.test'])
        ->assertOk();

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['email' => 'outro@show.test'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('requires the current password when the organizer changes his own password', function () {
    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'errada-123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    actingWithToken($this->organizer)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'senha-atual-1'])
        ->assertOk();

    $this->postJson('/api/v1/auth/login', ['email' => 'ana@show.test', 'password' => 'nova-senha-1'])->assertOk();
});

it('keeps the current token but revokes the others when the organizer changes his password', function () {
    $current = $this->organizer->createToken('atual')->plainTextToken;
    $this->organizer->createToken('outro');

    app('auth')->forgetGuards();
    $this->withToken($current)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'senha-atual-1'])
        ->assertOk();

    expect($this->organizer->tokens()->pluck('name')->all())->toBe(['atual']);
});

it('revokes every token of the organizer when the admin changes the password', function () {
    $this->organizer->createToken('a');
    $this->organizer->createToken('b');

    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])
        ->assertOk();

    expect($this->organizer->tokens()->count())->toBe(0);
});

it('requires at least one field', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('forbids editing another organizer, and customers', function () {
    $other = User::factory()->organizer()->create();
    $customer = User::factory()->customer()->create();

    actingWithToken($this->organizer)->patchJson("/api/v1/organizers/{$other->id}", ['name' => 'X'])->assertForbidden();
    actingWithToken($customer)->patchJson("/api/v1/organizers/{$this->organizer->id}", ['name' => 'X'])->assertForbidden();
});

it('answers 404 when the id is not an organizer', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($this->admin)->patchJson("/api/v1/organizers/{$customer->id}", ['name' => 'X'])->assertNotFound();
});

it('does not let the client change the role', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['name' => 'Ana', 'role' => 'admin'])
        ->assertOk()
        ->assertJsonPath('data.role', 'organizer');
});

it('requires the password confirmation to match when changing the password', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    actingWithToken($this->admin)
        ->patchJson("/api/v1/organizers/{$this->organizer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'diferente-123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(Hash::check('senha-atual-1', $this->organizer->fresh()->password))->toBeTrue();
});
