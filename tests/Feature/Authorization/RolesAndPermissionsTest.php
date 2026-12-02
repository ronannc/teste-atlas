<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);

    // Rota descartável para exercitar Sanctum + Spatie + Gate::before de ponta a ponta.
    Route::middleware(['auth:sanctum', 'can:events.create'])
        ->get('/api/v1/_probe', fn () => response()->json(['ok' => true]));
});

function tokenFor(User $user): string
{
    return $user->createToken('t')->plainTextToken;
}

it('creates the three roles and is idempotent', function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Role::pluck('name')->sort()->values()->all())->toBe(['admin', 'customer', 'organizer']);
});

it('lets the admin through any ability without explicit permissions', function () {
    $admin = User::factory()->admin()->create();

    $this->withToken(tokenFor($admin))->getJson('/api/v1/_probe')->assertOk();
});

it('never attaches permissions to the admin: the role alone is enough', function () {
    $admin = User::factory()->admin()->create();

    expect($admin->getAllPermissions())->toBeEmpty()
        ->and(Role::findByName('admin', 'web')->permissions)->toBeEmpty()
        ->and($admin->can('qualquer.coisa'))->toBeTrue();
});

it('gives each non-admin role only the permissions it needs', function () {
    expect(Role::findByName('organizer', 'web')->permissions->pluck('name')->all())->toBe(['events.manage-own'])
        ->and(Role::findByName('customer', 'web')->permissions->pluck('name')->sort()->values()->all())->toBe(['events.view-any', 'reservations.manage-own', 'tickets.manage-own'])
        ->and(Role::findByName('admin', 'web')->permissions)->toBeEmpty();
});

it('denies a role that lacks the permission', function () {
    $customer = User::factory()->customer()->create();

    $this->withToken(tokenFor($customer))->getJson('/api/v1/_probe')->assertForbidden();
});

it('allows a role that holds the permission, resolved through a Sanctum token', function () {
    Permission::findOrCreate('events.create', 'web');
    Role::findByName('organizer', 'web')->givePermissionTo('events.create');
    $organizer = User::factory()->organizer()->create();

    $this->withToken(tokenFor($organizer))->getJson('/api/v1/_probe')->assertOk();
});

it('requires authentication', function () {
    $this->getJson('/api/v1/_probe')->assertUnauthorized();
});
