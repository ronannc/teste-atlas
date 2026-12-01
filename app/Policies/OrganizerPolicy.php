<?php

namespace App\Policies;

use App\Models\User;

/**
 * Regras sobre organizadores. O admin passa por `Gate::before`, então aqui só entra o que mais é permitido:
 * o organizador enxergar e editar o PRÓPRIO cadastro.
 */
class OrganizerPolicy
{
    public function viewAny(User $actor): bool
    {
        return false;
    }

    public function view(User $actor, User $organizer): bool
    {
        return $actor->is($organizer);
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, User $organizer): bool
    {
        return $actor->is($organizer);
    }

    public function delete(User $actor, User $organizer): bool
    {
        return false;
    }
}
