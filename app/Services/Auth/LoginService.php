<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginService
{
    /**
     * Valida as credenciais e emite um token pessoal do Sanctum.
     *
     * A mesma mensagem vale para e-mail inexistente e senha errada (não revela se o e-mail existe).
     *
     * @return array{token: string, user: User}
     *
     * @throws ValidationException
     */
    public function execute(string $email, string $password): array
    {
        $user = User::query()->where('email', strtolower($email))->first();

        if ($user === null) {
            // Gasta o mesmo tempo de uma verificação real para não vazar a existência do e-mail.
            Hash::make($password);
        }

        if ($user === null || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['email' => [trans('auth.failed')]]);
        }

        return [
            'token' => $user->createToken('api')->plainTextToken,
            'user' => $user,
        ];
    }
}
