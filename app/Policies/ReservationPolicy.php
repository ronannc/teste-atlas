<?php

namespace App\Policies;

use App\Models\Reservation;
use App\Models\User;

/**
 * Reservas. O admin passa por `Gate::before`, só pela role.
 *
 * - `reservations.manage-own` (cliente): reserva e vê as PRÓPRIAS reservas. O organizador não tem acesso.
 */
class ReservationPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('reservations.manage-own');
    }

    public function view(User $actor, Reservation $reservation): bool
    {
        return $actor->can('reservations.manage-own') && $reservation->user_id === $actor->getKey();
    }

    /** Cancelar uma compra: o dono (dentro do prazo, checado no service) e o admin. */
    public function cancel(User $actor, Reservation $reservation): bool
    {
        return $actor->can('reservations.manage-own') && $reservation->user_id === $actor->getKey();
    }

    public function create(User $actor): bool
    {
        return $actor->can('reservations.manage-own');
    }
}
