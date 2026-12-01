<?php

namespace App\Policies;

use App\Models\User;

/**
 * Regras sobre clientes. O admin passa por `Gate::before`, então aqui só entra o que mais é permitido:
 * o cliente ver, editar e remover o PRÓPRIO cadastro. Não há `create`: o cliente se autocadastra.
 */
class CustomerPolicy
{
    public function viewAny(User $actor): bool
    {
        return false;
    }

    public function view(User $actor, User $customer): bool
    {
        return $actor->is($customer);
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, User $customer): bool
    {
        return $actor->is($customer);
    }

    public function delete(User $actor, User $customer): bool
    {
        return $actor->is($customer);
    }
}
