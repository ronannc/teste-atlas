<?php

namespace App\Services\Organizer;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexOrganizerService
{
    /**
     * @param  array{search?: string|null, sort?: string|null, direction?: string|null}  $filters
     * @return LengthAwarePaginator<int, User>
     */
    public function execute(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return User::query()
            ->role(RoleName::Organizer->value)
            ->with('roles')
            ->search($filters['search'] ?? null)
            ->listingOrder($filters['sort'] ?? null, $filters['direction'] ?? null)
            ->paginate($perPage);
    }
}
