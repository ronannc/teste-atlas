<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->create([
        'email' => 'maria@mail.test',
        'password' => 'senha-atual-1',
    ]);
});

it('lets a customer edit his own name and email', function () {
    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['name' => 'Maria Nova', 'email' => 'MARIA.NOVA@mail.test'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Maria Nova')
        ->assertJsonPath('data.email', 'maria.nova@mail.test');
});

it('lets the admin edit any customer without the current password', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])
        ->assertOk();

    expect(Hash::check('nova-senha-1', $this->customer->fresh()->password))->toBeTrue();
});

it('requires the current password when the customer changes his own password', function () {
    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'errada-123'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'senha-atual-1'])
        ->assertOk();
});

it('keeps the current token and revokes the others when the customer changes his password', function () {
    $current = $this->customer->createToken('atual')->plainTextToken;
    $this->customer->createToken('outro');

    app('auth')->forgetGuards();
    $this->withToken($current)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1', 'current_password' => 'senha-atual-1'])
        ->assertOk();

    expect($this->customer->tokens()->pluck('name')->all())->toBe(['atual']);
});

it('sets the CPF protected: encrypted, hashed and masked', function () {
    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['cpf' => '529.982.247-25'])
        ->assertOk()
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.has_cpf', true)
        ->assertJsonMissingPath('data.cpf_hash');

    $row = DB::table('users')->find($this->customer->id);

    expect($row->cpf)->not->toContain('52998224725')
        ->and($row->cpf_hash)->toHaveLength(64)
        ->and($this->customer->fresh()->cpf)->toBe('52998224725');
});

it('lets the admin set a customer CPF', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['cpf' => '52998224725'])
        ->assertOk()
        ->assertJsonPath('data.has_cpf', true);
});

it('rejects an invalid CPF and a CPF used by another account', function () {
    User::factory()->customer()->withCpf('529.982.247-25')->create();

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['cpf' => '111.111.111-11'])
        ->assertUnprocessable()->assertJsonValidationErrors('cpf');

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['cpf' => '52998224725'])
        ->assertUnprocessable()->assertJsonValidationErrors('cpf');
});

it('accepts the customer own CPF again', function () {
    $owner = User::factory()->customer()->withCpf('529.982.247-25')->create();

    actingWithToken($owner)
        ->patchJson("/api/v1/customers/{$owner->id}", ['cpf' => '529.982.247-25'])
        ->assertOk();
});

it('removes the CPF and its hash with null', function () {
    $owner = User::factory()->customer()->withCpf('529.982.247-25')->create();

    actingWithToken($owner)
        ->patchJson("/api/v1/customers/{$owner->id}", ['cpf' => null])
        ->assertOk()
        ->assertJsonPath('data.cpf', null)
        ->assertJsonPath('data.has_cpf', false);

    $row = DB::table('users')->find($owner->id);

    expect($row->cpf)->toBeNull()->and($row->cpf_hash)->toBeNull();
});

it('rejects duplicated email, short password and empty body', function () {
    User::factory()->create(['email' => 'outro@mail.test']);

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['email' => 'outro@mail.test'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');

    actingWithToken($this->admin)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'curta', 'password_confirmation' => 'curta'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", [])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('requires the password confirmation to match when changing the password', function () {
    actingWithToken($this->admin)
        ->patchJson("/api/v1/customers/{$this->customer->id}", ['password' => 'nova-senha-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    actingWithToken($this->customer)
        ->patchJson("/api/v1/customers/{$this->customer->id}", [
            'password' => 'nova-senha-1',
            'password_confirmation' => 'diferente-123',
            'current_password' => 'senha-atual-1',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(Hash::check('senha-atual-1', $this->customer->fresh()->password))->toBeTrue();
});
