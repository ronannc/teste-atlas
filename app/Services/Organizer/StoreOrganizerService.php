<?php

namespace App\Services\Organizer;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StoreOrganizerService
{
    /**
     * Cadastra um organizador. A role é sempre `organizer`, nunca vem da requisição.
     *
     * @param  array{name: string, email: string, password: string}  $data
     */
    public function execute(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $organizer = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $organizer->assignRole(RoleName::Organizer);

            return $organizer;
        });
    }
}
