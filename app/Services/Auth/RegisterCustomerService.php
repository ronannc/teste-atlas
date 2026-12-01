<?php

namespace App\Services\Auth;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RegisterCustomerService
{
    /**
     * Cadastra um cliente. A role é sempre `customer`, nunca vem da requisição.
     *
     * @param  array{name: string, email: string, password: string, cpf?: string|null}  $data
     */
    public function execute(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $user->setCpf($data['cpf'] ?? null);
            $user->save();
            $user->assignRole(RoleName::Customer);

            return $user;
        });
    }
}
