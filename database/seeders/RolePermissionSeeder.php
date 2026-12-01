<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Permissions por role, no formato `recurso.ação`. Cada spec de contexto acrescenta as suas.
     * O admin não aparece aqui: passa por qualquer verificação via Gate::before.
     *
     * @var array<string, list<string>>
     */
    private const PERMISSIONS = [
        RoleName::Organizer->value => [],
        RoleName::Customer->value => [],
    ];

    /**
     * Idempotente: pode rodar a cada `docker compose up`.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::findOrCreate(RoleName::Admin->value, 'web');

        foreach (self::PERMISSIONS as $roleName => $permissions) {
            $role = Role::findOrCreate($roleName, 'web');

            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }

            $role->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
