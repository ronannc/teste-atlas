<?php

namespace App\Services\User;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class CreateAdminService
{
    /**
     * Cria o administrador (ou reaproveita o existente) e garante a role `admin`.
     *
     * Idempotente: se o e-mail já existe, a senha NÃO é alterada.
     */
    public function execute(string $name, string $email, string $password): User
    {
        return DB::transaction(function () use ($name, $email, $password): User {
            $user = User::firstOrCreate(
                ['email' => strtolower($email)],
                ['name' => $name, 'password' => $password],
            );

            Role::findOrCreate(RoleName::Admin->value, 'web');

            if (! $user->hasRole(RoleName::Admin)) {
                $user->assignRole(RoleName::Admin);
            }

            return $user;
        });
    }
}
