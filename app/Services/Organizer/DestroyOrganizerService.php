<?php

namespace App\Services\Organizer;

use App\Models\User;
use App\Services\User\AnonymizeUserService;

class DestroyOrganizerService
{
    public function __construct(private readonly AnonymizeUserService $anonymize) {}

    /**
     * Remove o organizador por anonimização + soft delete.
     *
     * A trava "organizador com evento em aberto (`starts_at` no futuro) não pode ser removido" entra
     * junto com a spec `eventos`; eventos que já aconteceram não bloqueiam.
     */
    public function execute(User $organizer): void
    {
        $this->anonymize->execute($organizer);
    }
}
