<?php

namespace App\Services\Sector;

use App\Models\Event;
use App\Models\Sector;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexSectorService
{
    /**
     * @param  array{sort?: string|null, direction?: string|null}  $filters
     * @return LengthAwarePaginator<int, Sector>
     */
    public function execute(Event $event, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $event->sectors()
            ->listingOrder($filters['sort'] ?? null, $filters['direction'] ?? null)
            ->paginate($perPage);
    }
}
