<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;

/**
 * Eventos. O admin passa por `Gate::before`, só pela role.
 *
 * - `events.view-any` (cliente): consulta qualquer evento (catálogo).
 * - `events.manage-own` (organizador): cria eventos e vê, edita e remove só os que são dele.
 */
class EventPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('events.view-any') || $actor->can('events.manage-own');
    }

    public function view(User $actor, Event $event): bool
    {
        return $actor->can('events.view-any') || $this->manages($actor, $event);
    }

    public function create(User $actor): bool
    {
        return $actor->can('events.manage-own');
    }

    public function update(User $actor, Event $event): bool
    {
        return $this->manages($actor, $event);
    }

    public function delete(User $actor, Event $event): bool
    {
        return $this->manages($actor, $event);
    }

    /** Indicadores de reservas do evento: o dono e o admin. */
    public function viewStats(User $actor, Event $event): bool
    {
        return $this->manages($actor, $event);
    }

    /** Relatório de vendas do evento: o dono e o admin. */
    public function viewSalesReport(User $actor, Event $event): bool
    {
        return $this->manages($actor, $event);
    }

    private function manages(User $actor, Event $event): bool
    {
        return $actor->can('events.manage-own') && $event->organizer_id === $actor->getKey();
    }
}
