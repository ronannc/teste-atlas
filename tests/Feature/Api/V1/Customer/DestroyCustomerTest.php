<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->withCpf('529.982.247-25')->create([
        'name' => 'Maria Cliente',
        'email' => 'maria@mail.test',
        'password' => 'senha-atual-1',
    ]);
});

it('requires the own password when the customer removes himself', function () {
    actingWithToken($this->customer)
        ->deleteJson("/api/v1/customers/{$this->customer->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    actingWithToken($this->customer)
        ->deleteJson("/api/v1/customers/{$this->customer->id}", ['password' => 'errada-123'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    expect($this->customer->fresh())->not->toBeNull();
});

it('lets the customer remove himself with the right password, anonymizing everything personal', function () {
    $this->customer->createToken('a');

    actingWithToken($this->customer)
        ->deleteJson("/api/v1/customers/{$this->customer->id}", ['password' => 'senha-atual-1'])
        ->assertNoContent();

    $row = DB::table('users')->find($this->customer->id);

    expect($row->deleted_at)->not->toBeNull()
        ->and($row->name)->toBe('Usuário removido')
        ->and($row->email)->toBe("anonimizado-{$this->customer->id}@anonimizado.invalid")
        ->and($row->cpf)->toBeNull()
        ->and($row->cpf_hash)->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $this->customer->id)->count())->toBe(0);
});

it('lets the admin remove any customer without a password', function () {
    actingWithToken($this->admin)
        ->deleteJson("/api/v1/customers/{$this->customer->id}")
        ->assertNoContent();

    expect(User::find($this->customer->id))->toBeNull()
        ->and(User::withTrashed()->find($this->customer->id)->cpf_hash)->toBeNull();
});

it('stops the removed customer from logging in and frees the email and the CPF', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertNoContent();

    $this->postJson('/api/v1/auth/login', ['email' => 'maria@mail.test', 'password' => 'senha-atual-1'])
        ->assertUnprocessable();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Maria Nova',
        'email' => 'maria@mail.test',
        'password' => 'senha-nova-123',
        'password_confirmation' => 'senha-nova-123',
        'cpf' => '529.982.247-25',
    ])->assertCreated();
});

it('removes the customer from listings and makes the id answer 404', function () {
    actingWithToken($this->admin)->deleteJson("/api/v1/customers/{$this->customer->id}")->assertNoContent();

    actingWithToken($this->admin)->getJson('/api/v1/customers')->assertOk()->assertJsonCount(0, 'data');
    actingWithToken($this->admin)->getJson("/api/v1/customers/{$this->customer->id}")->assertNotFound();
});
