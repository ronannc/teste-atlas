<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

/**
 * Ingressos. O admin passa por `Gate::before`, só pela role.
 *
 * - `tickets.manage-own` (cliente): vê os PRÓPRIOS ingressos e o QR deles.
 */
class TicketPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('tickets.manage-own');
    }

    public function view(User $actor, Ticket $ticket): bool
    {
        return $actor->can('tickets.manage-own') && $ticket->user_id === $actor->getKey();
    }
}
