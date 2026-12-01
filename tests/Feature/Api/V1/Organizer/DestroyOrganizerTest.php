<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->organizer = User::factory()->organizer()->create([
        'name' => 'Ana Organizadora',
        'email' => 'ana@show.test',
        'password' => 'senha-atual-1',
    ]);
});

it('anonymizes and soft deletes the organizer, revoking tokens', function () {
    $this->organizer->createToken('a');
    $oldPasswordHash = $this->organizer->password;

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();

    $row = DB::table('users')->find($this->organizer->id);

    expect($row->deleted_at)->not->toBeNull()
        ->and($row->name)->toBe('Usuário removido')
        ->and($row->email)->toBe("anonimizado-{$this->organizer->id}@anonimizado.invalid")
        ->and($row->cpf)->toBeNull()
        ->and($row->cpf_hash)->toBeNull()
        ->and($row->password)->not->toBe($oldPasswordHash)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $this->organizer->id)->count())->toBe(0);
});

it('removes the organizer from listings and makes the id answer 404', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();

    actingWithToken($this->admin)->getJson('/api/v1/organizers')->assertOk()->assertJsonCount(0, 'data');
    actingWithToken($this->admin)->getJson("/api/v1/organizers/{$this->organizer->id}")->assertNotFound();
});

it('stops the removed organizer from logging in', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();

    $this->postJson('/api/v1/auth/login', ['email' => 'ana@show.test', 'password' => 'senha-atual-1'])
        ->assertUnprocessable();
});

it('frees the original email for a new registration', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertNoContent();

    actingWithToken($this->admin)
        ->postJson('/api/v1/organizers', ['name' => 'Nova Ana', 'email' => 'ana@show.test', 'password' => 'senha-nova-123', 'password_confirmation' => 'senha-nova-123'])
        ->assertCreated();
});

it('answers 404 for a customer id and forbids non admins', function () {
    $customer = User::factory()->customer()->create();

    actingWithToken($this->admin)->deleteJson("/api/v1/organizers/{$customer->id}")->assertNotFound();
    actingWithToken($customer)->deleteJson("/api/v1/organizers/{$this->organizer->id}")->assertForbidden();
});
