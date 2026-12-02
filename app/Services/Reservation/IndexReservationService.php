<?php

namespace App\Services\Reservation;

use App\Enums\RoleName;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexReservationService
{
    /**
     * O cliente vê só as próprias reservas; o admin vê todas. Mais recentes primeiro.
     *
     * @param  array{state?: string|null, event_id?: int|string|null}  $filters
     * @return LengthAwarePaginator<int, Reservation>
     */
    public function execute(User $actor, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return Reservation::query()
            ->with('items.seat.sector')
            ->unless($actor->hasRole(RoleName::Admin), fn ($query) => $query->where('user_id', $actor->getKey()))
            ->when($filters['event_id'] ?? null, fn ($query, $eventId) => $query->where('event_id', $eventId))
            ->inState($filters['state'] ?? null)
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
