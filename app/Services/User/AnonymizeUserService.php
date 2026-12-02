<?php

namespace App\Services\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnonymizeUserService
{
    /** Domínio do e-mail de um cadastro anonimizado (não existe: `.invalid`). */
    public const EMAIL_DOMAIN = 'anonimizado.invalid';

    public function __construct(private readonly RevokeTokensService $revokeTokens) {}

    /**
     * Remoção LGPD: apaga os dados pessoais, revoga os tokens e faz soft delete.
     * O registro continua existindo só para preservar as chaves estrangeiras (eventos, compras).
     */
    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'name' => 'Usuário removido',
                // Libera o e-mail original para um novo cadastro e continua único por id.
                'email' => "anonimizado-{$user->id}@".self::EMAIL_DOMAIN,
                'password' => Str::random(64),
                'remember_token' => null,
            ]);
            $user->setCpf(null);
            $user->save();

            $this->revokeTokens->execute($user);

            $user->delete();
        });
    }
}
