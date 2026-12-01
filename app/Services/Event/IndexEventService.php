<?php

namespace App\Services\Event;

use App\Enums\RoleName;
use App\Models\Event;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexEventService
{
    /**
     * O escopo vem da role: admin e cliente enxergam todos os eventos; o organizador só os próprios.
     * Nenhum filtro é aplicado por padrão.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Event>
     */
    public function execute(array $filters, User $actor, int $perPage = 15): LengthAwarePaginator
    {
        return Event::query()
            ->visibleTo($actor)
            ->when(
                $actor->hasRole(RoleName::Admin) && filled($filters['organizer_id'] ?? null),
                fn ($query) => $query->where('organizer_id', $filters['organizer_id']),
            )
            ->search($filters['search'] ?? null)
            ->startsFrom($filters['starts_from'] ?? null)
            ->startsTo($filters['starts_to'] ?? null)
            ->listingOrder($filters['sort'] ?? null, $filters['direction'] ?? null)
            ->paginate($perPage);
    }
}
