<?php

namespace App\Console\Commands;

use App\Services\User\CreateAdminService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('app:create-admin {--name= : Nome do administrador} {--email= : E-mail} {--password= : Senha (mínimo 8 caracteres)}')]
#[Description('Cria o administrador inicial (ou garante a role admin se o e-mail já existe)')]
class CreateAdminCommand extends Command
{
    public function handle(CreateAdminService $createAdmin): int
    {
        $data = [
            'name' => $this->option('name') ?? text('Nome', default: 'Administrador', required: true),
            'email' => $this->option('email') ?? text('E-mail', required: true),
            'password' => $this->option('password') ?? password('Senha (mínimo 8 caracteres)', required: true),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $user = $createAdmin->execute($data['name'], $data['email'], $data['password']);

        $this->components->info("Administrador pronto: {$user->email}");

        return self::SUCCESS;
    }
}
