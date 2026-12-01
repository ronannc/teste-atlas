<?php

namespace App\Services\Organizer;

use App\Models\User;
use App\Services\User\RevokeTokensService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateOrganizerService
{
    public function __construct(private readonly RevokeTokensService $revokeTokens) {}

    /**
     * Atualiza nome, e-mail e/ou senha. Trocar a senha revoga os tokens do organizador; quando ele
     * mesmo a troca, o token da requisição atual é mantido.
     *
     * @param  array{name?: string, email?: string, password?: string}  $data
     */
    public function execute(User $organizer, array $data, User $actor): User
    {
        return DB::transaction(function () use ($organizer, $data, $actor): User {
            $organizer->fill(Arr::only($data, ['name', 'email', 'password']));

            $passwordChanged = $organizer->isDirty('password');

            $organizer->save();

            if ($passwordChanged) {
                $this->revokeTokens->execute(
                    $organizer,
                    $actor->is($organizer) ? $actor->currentAccessToken() : null,
                );
            }

            return $organizer;
        });
    }
}
