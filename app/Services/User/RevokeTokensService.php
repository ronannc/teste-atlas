<?php

namespace App\Services\User;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

class RevokeTokensService
{
    /**
     * Revoga os tokens do usuário. Se `$except` for um token real (a sessão de quem acabou de
     * trocar a própria senha), ele é preservado.
     */
    public function execute(User $user, mixed $except = null): void
    {
        $user->tokens()
            ->when(
                $except instanceof PersonalAccessToken,
                fn ($query) => $query->whereKeyNot($except->getKey()),
            )
            ->delete();
    }
}
