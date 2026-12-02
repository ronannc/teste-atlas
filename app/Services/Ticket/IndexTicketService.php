<?php

namespace App\Services\Ticket;

use App\Enums\RoleName;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexTicketService
{
    /**
     * O cliente vê só os próprios ingressos; o admin vê todos. Mais recentes primeiro.
     *
     * @param  array{event_id?: int|string|null}  $filters
     * @return LengthAwarePaginator<int, Ticket>
     */
    public function execute(User $actor, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return Ticket::query()
            ->with('seat.sector')
            ->unless($actor->hasRole(RoleName::Admin), fn ($query) => $query->where('user_id', $actor->getKey()))
            ->when($filters['event_id'] ?? null, fn ($query, $eventId) => $query->where('event_id', $eventId))
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
