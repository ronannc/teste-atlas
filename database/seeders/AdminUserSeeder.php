<?php

namespace Database\Seeders;

use App\Services\User\CreateAdminService;
use Illuminate\Database\Seeder;

class AdminUserSeeder extends Seeder
{
    public function run(CreateAdminService $createAdmin): void
    {
        $email = config('admin.email');
        $password = config('admin.password');

        if (blank($email) || blank($password)) {
            $this->command?->warn('ADMIN_EMAIL ou ADMIN_PASSWORD vazio: administrador não criado.');

            return;
        }

        $createAdmin->execute((string) config('admin.name'), $email, $password);
    }
}
