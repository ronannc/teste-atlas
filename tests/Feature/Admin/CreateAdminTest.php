<?php

use App\Enums\RoleName;
use App\Models\User;
use App\Services\User\CreateAdminService;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Support\Facades\Hash;

it('creates the admin with the admin role', function () {
    $admin = app(CreateAdminService::class)->execute('Admin', 'Admin@Atlas.test', 'senha-segura-1');

    expect($admin->email)->toBe('admin@atlas.test')
        ->and($admin->hasRole(RoleName::Admin))->toBeTrue()
        ->and(Hash::check('senha-segura-1', $admin->password))->toBeTrue();
});

it('is idempotent and never changes the password of an existing admin', function () {
    $service = app(CreateAdminService::class);

    $first = $service->execute('Admin', 'admin@atlas.test', 'senha-segura-1');
    $second = $service->execute('Outro Nome', 'admin@atlas.test', 'outra-senha-9');

    expect($second->is($first))->toBeTrue()
        ->and(User::count())->toBe(1)
        ->and(Hash::check('senha-segura-1', $second->fresh()->password))->toBeTrue()
        ->and($second->roles)->toHaveCount(1);
});

it('promotes an existing user to admin', function () {
    $existing = User::factory()->create(['email' => 'admin@atlas.test']);

    $admin = app(CreateAdminService::class)->execute('Admin', 'admin@atlas.test', 'senha-segura-1');

    expect($admin->is($existing))->toBeTrue()
        ->and($admin->hasRole(RoleName::Admin))->toBeTrue();
});

it('seeds the admin from configuration, twice, without duplicating', function () {
    config(['admin.name' => 'Admin', 'admin.email' => 'admin@atlas.test', 'admin.password' => 'senha-segura-1']);

    $this->seed(AdminUserSeeder::class);
    $this->seed(AdminUserSeeder::class);

    expect(User::count())->toBe(1)
        ->and(User::first()->hasRole(RoleName::Admin))->toBeTrue();
});

it('skips the admin seed when email or password is missing', function () {
    config(['admin.email' => null, 'admin.password' => 'senha-segura-1']);
    $this->seed(AdminUserSeeder::class);

    config(['admin.email' => 'admin@atlas.test', 'admin.password' => '']);
    $this->seed(AdminUserSeeder::class);

    expect(User::count())->toBe(0);
});

it('creates the admin through the artisan command using the same service', function () {
    $this->artisan('app:create-admin', [
        '--name' => 'Admin',
        '--email' => 'admin@atlas.test',
        '--password' => 'senha-segura-1',
    ])->assertSuccessful();

    $this->artisan('app:create-admin', [
        '--name' => 'Admin',
        '--email' => 'admin@atlas.test',
        '--password' => 'senha-segura-1',
    ])->assertSuccessful();

    expect(User::count())->toBe(1)
        ->and(User::first()->hasRole(RoleName::Admin))->toBeTrue();
});

it('fails the command with invalid data', function () {
    $this->artisan('app:create-admin', [
        '--name' => 'Admin',
        '--email' => 'nao-e-email',
        '--password' => 'curta',
    ])->assertFailed();

    expect(User::count())->toBe(0);
});
